<?php

namespace App\Validacion;

use App\Log\Evento;
use App\Database\Conexion;
use App\Log\Log;
use App\Mail\CambioDeFechasMail;
use App\Models\Devolucion;
use App\Request\Request;

//Cambiar las fechas de una reserva confirmada antes del día del ingreso (RF-27, L2-17 y L2-66). El contrato de la API
//está en docs/api/cambio-de-fechas.md y las reglas de plata en la decisión #81 de docs/pagos-decisiones.md.
//
//Un solo flujo con tres casos, que se reconocen por las fechas (tipo()): extender (mismo ingreso, salida más tarde),
//reducir (dentro de las fechas actuales) y correr (cualquier otro). El total nuevo se calcula como al reservar, con el
//descuento de la estadía completa (#69), y la fecha de cobro se recalcula (#75).
//
//La plata (cuenta()):
//  - si el total sube, la diferencia se suma al saldo, salvo que el saldo ya esté pagado o que la fecha de cobro nueva
//    ya haya llegado: entonces se paga en el momento todo lo que falta, en una RESERVA DE PAGO vinculada
//    (reservas.cambio_de_reserva_id, sin grupo_id), como una extensión (#70): nace pendiente, guarda las noches nuevas
//    10 minutos y se paga entera como su seña. Al confirmarse el pago, el cambio se aplica (aplicarPagado);
//  - si baja, se descuenta del saldo pendiente;
//  - decisión #84: si la estadía queda con MENOS NOCHES (en las mismas fechas o en otras), se aplica la política de
//    cancelación sobre la seña entera: se retiene el % del tramo de hoy, como en una cancelación, y se suma a lo que hay
//    que pagar. Nunca más de lo que se ahorra con las noches que se sacan: así acortar nunca cuesta más que no acortar.
//    Con las mismas noches o más, no hay retención: es solo un cambio de precio (L2-17);
//  - decisión #81: si lo ya pagado supera lo que cuesta la reserva con las fechas nuevas, el cambio no se hace. Devolver
//    la diferencia gastaría la única devolución que el contrato permite por reserva (devolver marca devuelta=true), y
//    después la cancelación del propietario o una excepción ya no podrían devolver nada.
//
//La reserva de pago es plata de la original guardada en otra reserva del contrato: no se muestra como una reserva más
//(Mis reservas, la agenda, el calendario, las estadísticas, el no-show), se liquida con el ingreso de la original
//(Liquidacion) y sigue a la original si se cancela o es un no-show (CancelacionService, NoShow).
//
//Bloqueos: confirmar traba la original y su unidad (como una extensión y una reserva nueva), y pagar la reserva de
//pago traba primero la original (trabarOriginal), en el mismo orden.
class CambioDeFechas
{
    public const EXTENDER = 'extender';
    public const REDUCIR = 'reducir';
    public const CORRER = 'correr';

    public const ERROR_BAJA_CON_SALDO_PAGO = 'Ya pagaste más de lo que cuesta la reserva con esas fechas: el cambio no puede bajar el total por debajo de lo pagado';

    // ---------- la cuenta (sin base, para los tests unitarios) ----------

    //Qué tipo de cambio es (las fechas en AAAA-MM-DD, que se comparan como texto)
    public static function tipo(string $ingresoAnterior, string $egresoAnterior, string $ingresoNuevo, string $egresoNuevo): string
    {
        if ($ingresoNuevo === $ingresoAnterior && $egresoNuevo > $egresoAnterior) {
            return self::EXTENDER;
        }
        if ($ingresoNuevo >= $ingresoAnterior && $egresoNuevo <= $egresoAnterior) {
            return self::REDUCIR;
        }
        return self::CORRER;
    }

    //La plata de un cambio. $e: tipo, importe_anterior, importe_nuevo, noches_anteriores, noches_nuevas, sena (la seña
    //pagada), pagado (todo lo pagado), porcentaje_retencion (el del tramo de hoy), saldo_pagado y cobro_nuevo_llego (bool).
    //Devuelve ['diferencia', 'retencion', 'a_pagar_ahora', 'devolucion', 'saldo_nuevo', 'se_paga_ahora'],
    //o ['error' => ERROR_BAJA_CON_SALDO_PAGO] si lo pagado supera lo que cuesta con las fechas nuevas (#81).
    public static function cuenta(array $e): array
    {
        $diferencia = bcsub($e['importe_nuevo'], $e['importe_anterior'], 2);

        //Decisión #84: con menos noches se retiene el % del tramo sobre la seña entera, como al cancelar, con un tope:
        //lo que se ahorra (el total de antes menos el de ahora). Si con menos noches el total no baja, no hay nada que
        //retener. Con el saldo pagado no se puede acortar: siempre haría falta devolver plata (#81).
        $retencion = '0.00';
        if ((int) $e['noches_nuevas'] < (int) $e['noches_anteriores']) {
            if ($e['saldo_pagado']) {
                return ['error' => self::ERROR_BAJA_CON_SALDO_PAGO];
            }
            $politica = bcadd(bcdiv(bcmul($e['porcentaje_retencion'], $e['sena'], 6), '100', 6), '0.005', 2);//bcmath trunca: medio centavo antes de cortar redondea
            $ahorro = bcsub($e['importe_anterior'], $e['importe_nuevo'], 2);
            if (bccomp($ahorro, '0', 2) > 0) {
                $retencion = bccomp($politica, $ahorro, 2) <= 0 ? $politica : $ahorro;
            }
        }

        $totalACubrir = bcadd($e['importe_nuevo'], $retencion, 2);
        if (bccomp($e['pagado'], $totalACubrir, 2) > 0) {
            return ['error' => self::ERROR_BAJA_CON_SALDO_PAGO];
        }
        $falta = bcsub($totalACubrir, $e['pagado'], 2);
        $sePagaAhora = bccomp($falta, '0', 2) > 0 && ($e['saldo_pagado'] || $e['cobro_nuevo_llego']);

        return [
            'diferencia'    => $diferencia,
            'retencion'     => $retencion,
            'a_pagar_ahora' => $sePagaAhora ? $falta : '0.00',
            'devolucion'    => '0.00',//#81: un cambio nunca devuelve plata
            'saldo_nuevo'   => $sePagaAhora ? '0.00' : $falta,
            'se_paga_ahora' => $sePagaAhora,
        ];
    }

    // ---------- los endpoints ----------

    //GET /reservas/cambio-fechas: la cotización, sin guardar nada.
    //Devuelve ['cotizacion' => [...]] o ['error' => mensaje, 'codigo' => HTTP].
    public static function cotizar(int $huespedId, mixed $reservaId, mixed $ingreso, mixed $egreso): array
    {
        $pedido = self::validarPedido($reservaId, $ingreso, $egreso);
        if (isset($pedido['error'])) {
            return $pedido;
        }
        self::marcarVencidos($pedido['reserva_id']);
        $reserva = self::reservaDelHuesped($huespedId, $pedido['reserva_id'], false);
        if ($reserva === false) {
            return self::error('No encontramos esa reserva', 404);
        }
        return self::calcular($reserva, $pedido['ingreso'], $pedido['egreso']);
    }

    //POST /reservas/cambio-fechas: vuelve a calcular todo y lo aplica, o crea la reserva de pago si se paga ya.
    //Devuelve ['cambio' => [...], 'reserva_pago' => [...] o null, 'vence_en_utc' => ... o null] o un error.
    public static function confirmar(int $huespedId, mixed $reservaId, mixed $ingreso, mixed $egreso): array
    {
        $pedido = self::validarPedido($reservaId, $ingreso, $egreso);
        if (isset($pedido['error'])) {
            return $pedido;
        }
        self::marcarVencidos($pedido['reserva_id']);

        $pdo = Conexion::obtener();
        $pdo->beginTransaction();
        try {
            //Traba la original y su unidad hasta el commit: nadie toma esas noches mientras tanto
            $reserva = self::reservaDelHuesped($huespedId, $pedido['reserva_id'], true);
            if ($reserva === false) {
                $pdo->rollBack();
                return self::error('No encontramos esa reserva', 404);
            }
            $resultado = self::calcular($reserva, $pedido['ingreso'], $pedido['egreso']);
            if (isset($resultado['error'])) {
                $pdo->rollBack();
                return $resultado;
            }
            $cotizacion = $resultado['cotizacion'];
            $ahora = VencimientoReserva::ahora();

            $reservaPago = null;
            $expiraEn = null;
            if ($cotizacion['se_paga_ahora']) {
                $expiraEn = VencimientoReserva::vencimientoDesdeAhora();
                //Toda la reserva de pago es su seña (porcentaje_sena 100), sin saldo ni fecha de cobro, como una extensión.
                //Las mismas personas y la misma política que la original (las columnas son obligatorias).
                $pdo->prepare(
                    "INSERT INTO reservas (unidad_id, huesped_id, cambio_de_reserva_id, fecha_ingreso, fecha_egreso, cantidad_personas, estado,
                                           importe_sin_descuento, porcentaje_descuento,
                                           importe_total, porcentaje_sena, importe_sena, monto_faltante, fecha_cobro,
                                           retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15,
                                           politica_aceptada_en, bloqueo_expira_en, creado_en)
                     VALUES (?, ?, ?, ?, ?, ?, 'pendiente', NULL, 0, ?, 100, ?, 0, NULL, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $reserva['unidad_id'], $huespedId, $reserva['id'],
                    $cotizacion['nuevo']['ingreso'], $cotizacion['nuevo']['egreso'], $reserva['cantidad_personas'],
                    $cotizacion['a_pagar_ahora'], $cotizacion['a_pagar_ahora'],
                    $reserva['retencion_mas_de_30'], $reserva['retencion_de_15_a_30'], $reserva['retencion_menos_de_15'],
                    $ahora, $expiraEn, $ahora,
                ]);
                $reservaPago = (int) $pdo->lastInsertId();
            }

            $pdo->prepare(
                'INSERT INTO cambios_de_fecha (reserva_id, tipo, ingreso_anterior, egreso_anterior, ingreso_nuevo, egreso_nuevo,
                                               importe_anterior, importe_nuevo, importe_sin_descuento_nuevo, porcentaje_descuento_nuevo,
                                               fecha_cobro_nueva, diferencia, retencion, devolucion, a_pagar, saldo_nuevo,
                                               reserva_pago_id, estado, creado_en, aplicado_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $reserva['id'], $cotizacion['tipo'],
                $cotizacion['anterior']['ingreso'], $cotizacion['anterior']['egreso'],
                $cotizacion['nuevo']['ingreso'], $cotizacion['nuevo']['egreso'],
                $cotizacion['anterior']['importe_total'], $cotizacion['nuevo']['importe_total'],
                $cotizacion['nuevo']['importe_sin_descuento'], $cotizacion['nuevo']['porcentaje_descuento'] ?? '0.00',
                $cotizacion['nuevo']['fecha_cobro'], $cotizacion['diferencia'], $cotizacion['retencion'], $cotizacion['devolucion'],
                $cotizacion['a_pagar_ahora'], $cotizacion['saldo_nuevo'],
                $reservaPago, $reservaPago === null ? 'aplicado' : 'pendiente_pago', $ahora, $reservaPago === null ? $ahora : null,
            ]);
            $cambioId = (int) $pdo->lastInsertId();
            if ($reservaPago === null) {
                self::aplicar($cambioId);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;//lo atrapa el router y responde 500
        }

        if ($reservaPago === null) {
            self::avisarAplicado($cambioId);
        }
        return [
            'cambio'       => ['id' => $cambioId, 'estado' => $reservaPago === null ? 'aplicado' : 'pendiente_pago'] + $cotizacion,
            'reserva_pago' => $reservaPago === null ? null : [
                'id'            => $reservaPago,
                'importe_total' => $cotizacion['a_pagar_ahora'],
                'vence_en'      => VencimientoReserva::venceEnIso('pendiente', $expiraEn),
            ],
            'vence_en_utc' => $expiraEn,
        ];
    }

    // ---------- el pago de la reserva de pago (PagosController) ----------

    //Traba la reserva original de una reserva de pago antes de trabar la reserva de pago (el mismo orden que confirmar).
    //Si $reservaId no es una reserva de pago del huésped, no hace nada. Va dentro de una transacción.
    public static function trabarOriginal(int $huespedId, int $reservaId): void
    {
        $pdo = Conexion::obtener();
        $consulta = $pdo->prepare('SELECT cambio_de_reserva_id FROM reservas WHERE id = ? AND huesped_id = ?');
        $consulta->execute([$reservaId, $huespedId]);
        $originalId = $consulta->fetchColumn();
        if ($originalId !== false && $originalId !== null) {
            $pdo->prepare('SELECT id FROM reservas WHERE id = ? FOR UPDATE')->execute([$originalId]);
        }
    }

    //Por qué no se puede pagar esa reserva, como [mensaje, código HTTP], o null si no tiene que ver con un cambio:
    //  - una reserva de pago se paga entera como seña, y solo mientras la original sigue confirmada, antes del ingreso,
    //    con el cambio esperando el pago;
    //  - el saldo de una reserva con un cambio esperando el pago no se paga suelto: el cambio ya lo incluye.
    //$reserva: la fila que se paga, con cambio_de_reserva_id; $tipo: 'sena' o 'saldo'.
    public static function problemaParaPagar(array $reserva, string $tipo): ?array
    {
        $pdo = Conexion::obtener();
        if (($reserva['cambio_de_reserva_id'] ?? null) === null) {
            if ($tipo !== 'saldo') {
                return null;
            }
            $consulta = $pdo->prepare('SELECT 1 FROM reservas WHERE cambio_de_reserva_id = ? AND ' . VencimientoReserva::pendienteVigente() . ' LIMIT 1');
            $consulta->execute([$reserva['id']]);
            return $consulta->fetchColumn() === false
                ? null
                : ['Tenés un cambio de fechas esperando el pago, que ya incluye el saldo: pagá el cambio', 409];
        }
        if ($tipo !== 'sena') {
            return ['El cambio de fechas se paga entero, en un solo pago: no tiene saldo', 409];
        }
        if (VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']) !== 'pendiente') {
            return null;//pagada, vencida o cancelada: lo responde la regla común de los pagos
        }
        $consulta = $pdo->prepare(
            "SELECT r.estado, r.fecha_ingreso, c.estado AS cambio
             FROM reservas r JOIN cambios_de_fecha c ON c.reserva_id = r.id AND c.reserva_pago_id = ?
             WHERE r.id = ?"
        );
        $consulta->execute([$reserva['id'], $reserva['cambio_de_reserva_id']]);
        $original = $consulta->fetch();
        if ($original === false || $original['estado'] !== 'confirmada' || $original['cambio'] !== 'pendiente_pago'
            || $original['fecha_ingreso'] <= ValidadorFechas::hoy()->format('Y-m-d')) {
            return ['Ese cambio de fechas ya no se puede pagar: la reserva cambió', 409];
        }
        return null;
    }

    //Aplica el cambio de una reserva de pago recién pagada (dentro de la transacción del pago, con la original trabada).
    //Devuelve el id del cambio aplicado, o null si $reservaPagoId no es la reserva de pago de un cambio esperando el pago.
    public static function aplicarPagado(int $reservaPagoId): ?int
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT id FROM cambios_de_fecha WHERE reserva_pago_id = ? AND estado = 'pendiente_pago' FOR UPDATE"
        );
        $consulta->execute([$reservaPagoId]);
        $cambioId = $consulta->fetchColumn();
        if ($cambioId === false) {
            return null;
        }
        Conexion::obtener()->prepare("UPDATE cambios_de_fecha SET estado = 'aplicado', aplicado_en = ? WHERE id = ?")
            ->execute([VencimientoReserva::ahora(), $cambioId]);
        self::aplicar((int) $cambioId);
        return (int) $cambioId;
    }

    //Les avisa al huésped y al propietario que se aplicó el cambio. Nunca lanza excepciones.
    public static function avisarAplicado(int $cambioId): void
    {
        try {
            $consulta = Conexion::obtener()->prepare(
                'SELECT c.ingreso_anterior, c.egreso_anterior, c.ingreso_nuevo, c.egreso_nuevo, c.importe_nuevo, c.a_pagar,
                        c.saldo_nuevo, c.fecha_cobro_nueva, u.nombre AS unidad,
                        h.id AS huesped_id, h.nombre AS huesped_nombre, h.mail AS huesped_mail,
                        p.id AS propietario_id, p.nombre AS propietario_nombre, p.mail AS propietario_mail
                 FROM cambios_de_fecha c
                 JOIN reservas r ON r.id = c.reserva_id
                 JOIN unidades u ON u.id = r.unidad_id
                 JOIN usuarios h ON h.id = r.huesped_id
                 JOIN usuarios p ON p.id = u.propietario_id
                 WHERE c.id = ?'
            );
            $consulta->execute([$cambioId]);
            $c = $consulta->fetch();
            if ($c === false) {
                return;
            }
            CambioDeFechasMail::alHuesped(
                ['id' => $c['huesped_id'], 'nombre' => $c['huesped_nombre'], 'mail' => $c['huesped_mail']],
                $c['unidad'], $c['ingreso_nuevo'], $c['egreso_nuevo'], $c['importe_nuevo'], $c['a_pagar'], $c['saldo_nuevo'],
                bccomp($c['saldo_nuevo'], '0', 2) > 0 ? CobroDelSaldo::limiteDePago($c['fecha_cobro_nueva'], $c['ingreso_nuevo']) : null
            );
            CambioDeFechasMail::alPropietario(
                ['id' => $c['propietario_id'], 'nombre' => $c['propietario_nombre'], 'mail' => $c['propietario_mail']],
                $c['unidad'], $c['huesped_nombre'], $c['ingreso_anterior'], $c['egreso_anterior'], $c['ingreso_nuevo'], $c['egreso_nuevo']
            );
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar el cambio de fechas', $e, ['cambio_id' => $cambioId]);
        }
    }

    // ---------- lo que usan los demás ----------

    //Pasa a 'vencido' los cambios cuya reserva de pago ya no espera el pago (venció, o se canceló sin pagar).
    //$reservaId: solo los de esa reserva original; null, todos. Es seguro de repetir.
    public static function marcarVencidos(?int $reservaId = null): void
    {
        $consulta = Conexion::obtener()->prepare(
            "UPDATE cambios_de_fecha c JOIN reservas p ON p.id = c.reserva_pago_id
             SET c.estado = 'vencido'
             WHERE c.estado = 'pendiente_pago' AND p.estado <> 'confirmada' AND NOT " . VencimientoReserva::pendienteVigente('p')
                . ($reservaId === null ? '' : ' AND c.reserva_id = ?')
        );
        $consulta->execute($reservaId === null ? [] : [$reservaId]);
    }

    //Si el huésped puede pedir un cambio de fechas de esta reserva (para el botón de Mis reservas).
    //$fila: estado (el visible), fecha_ingreso, extiende_reserva_id y cambio_de_reserva_id; $hayPendiente: si tiene
    //un cambio esperando el pago.
    public static function puedeCambiar(array $fila, bool $hayPendiente): bool
    {
        return $fila['estado'] === 'confirmada'
            && ($fila['extiende_reserva_id'] ?? null) === null
            && ($fila['cambio_de_reserva_id'] ?? null) === null
            && $fila['fecha_ingreso'] > ValidadorFechas::hoy()->format('Y-m-d')
            && !$hayPendiente;
    }

    //Los cambios de las reservas de un huésped, para Mis reservas:
    //['pendientes' => [reserva_id => cambio_pendiente], 'aplicados' => [reserva_id => [cambio, ...]]]
    public static function deLasReservasDe(int $huespedId): array
    {
        self::marcarVencidosDe($huespedId);
        $consulta = Conexion::obtener()->prepare(
            "SELECT c.id, c.reserva_id, c.tipo, c.ingreso_anterior, c.egreso_anterior, c.ingreso_nuevo, c.egreso_nuevo,
                    c.diferencia, c.retencion, c.devolucion, c.a_pagar, c.reserva_pago_id, c.estado, c.aplicado_en,
                    p.bloqueo_expira_en
             FROM cambios_de_fecha c
             JOIN reservas r ON r.id = c.reserva_id
             LEFT JOIN reservas p ON p.id = c.reserva_pago_id
             WHERE r.huesped_id = ? AND c.estado IN ('pendiente_pago', 'aplicado')
             ORDER BY c.id"
        );
        $consulta->execute([$huespedId]);
        $resultado = ['pendientes' => [], 'aplicados' => []];
        foreach ($consulta->fetchAll() as $c) {
            $reservaId = (int) $c['reserva_id'];
            if ($c['estado'] === 'pendiente_pago') {
                $resultado['pendientes'][$reservaId] = [
                    'id'              => (int) $c['id'],
                    'ingreso'         => $c['ingreso_nuevo'],
                    'egreso'          => $c['egreso_nuevo'],
                    'reserva_pago_id' => (int) $c['reserva_pago_id'],
                    'a_pagar'         => $c['a_pagar'],
                    'vence_en'        => VencimientoReserva::venceEnIso('pendiente', $c['bloqueo_expira_en']),
                ];
                continue;
            }
            $resultado['aplicados'][$reservaId][] = [
                'id'               => (int) $c['id'],
                'tipo'             => $c['tipo'],
                'ingreso_anterior' => $c['ingreso_anterior'],
                'egreso_anterior'  => $c['egreso_anterior'],
                'ingreso_nuevo'    => $c['ingreso_nuevo'],
                'egreso_nuevo'     => $c['egreso_nuevo'],
                'diferencia'       => $c['diferencia'],
                'retencion'        => $c['retencion'],
                'devolucion'       => $c['devolucion'],
                'aplicado_en'      => str_replace(' ', 'T', $c['aplicado_en']) . 'Z',
            ];
        }
        return $resultado;
    }

    //Las reservas de pago de una original que todavía tienen algo (pagadas, o esperando el pago), con lo necesario para
    //seguirla si se cancela o es un no-show. $bloquear: FOR UPDATE, dentro de una transacción.
    public static function reservasDePago(int $originalId, bool $bloquear = false): array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT id, estado, bloqueo_expira_en FROM reservas
             WHERE cambio_de_reserva_id = ? AND (estado = 'confirmada' OR " . VencimientoReserva::pendienteVigente() . ')
             ORDER BY id' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$originalId]);
        return $consulta->fetchAll();
    }

    //SQL: lo que la reserva $alias tiene que cobrar en su propia reserva del contrato. Es su total menos lo pagado en
    //sus reservas de pago, que se liquidan aparte (Liquidacion: así la original no queda "retenida por deuda").
    public static function importePropio(string $alias): string
    {
        return "($alias.importe_total - COALESCE((SELECT SUM(gp.monto_pesos) FROM pagos gp JOIN reservas rp ON rp.id = gp.reserva_id
                                                  WHERE rp.cambio_de_reserva_id = $alias.id AND gp.tipo = 'sena' AND gp.estado = 'confirmado'), 0))";
    }

    // ---------- privadas ----------

    //Lleva la reserva original a las fechas y la plata del cambio. Va dentro de una transacción, con la original trabada.
    //Si cambia la fecha de cobro, los recordatorios del saldo vuelven a empezar (se cuentan desde la fecha nueva).
    private static function aplicar(int $cambioId): void
    {
        $pdo = Conexion::obtener();
        $consulta = $pdo->prepare('SELECT c.*, r.fecha_cobro FROM cambios_de_fecha c JOIN reservas r ON r.id = c.reserva_id WHERE c.id = ?');
        $consulta->execute([$cambioId]);
        $c = $consulta->fetch();
        $pdo->prepare(
            'UPDATE reservas SET fecha_ingreso = ?, fecha_egreso = ?, importe_sin_descuento = ?, porcentaje_descuento = ?,
                                 importe_total = ?, fecha_cobro = ?, monto_faltante = ?
             WHERE id = ?'
        )->execute([
            $c['ingreso_nuevo'], $c['egreso_nuevo'], $c['importe_sin_descuento_nuevo'], $c['porcentaje_descuento_nuevo'],
            $c['importe_nuevo'], $c['fecha_cobro_nueva'], $c['saldo_nuevo'], $c['reserva_id'],
        ]);
        if ($c['fecha_cobro'] !== $c['fecha_cobro_nueva']) {
            $pdo->prepare('DELETE FROM recordatorios_saldo WHERE reserva_id = ?')->execute([$c['reserva_id']]);
        }
        Evento::registrar('reserva.fechas_cambiadas', ['reserva_id' => (int) $c['reserva_id']], [
            'antes' => $c['ingreso_anterior'] . ' al ' . $c['egreso_anterior'],
            'ahora' => $c['ingreso_nuevo'] . ' al ' . $c['egreso_nuevo'],
            'importe_total' => $c['importe_nuevo'], 'cambio_id' => $cambioId,
        ]);
    }

    //Valida el pedido. Devuelve ['reserva_id' => n, 'ingreso' => fecha, 'egreso' => fecha] o un error.
    private static function validarPedido(mixed $reservaId, mixed $ingreso, mixed $egreso): array
    {
        $id = Request::entero($reservaId);
        if ($id === null) {
            return self::error('No encontramos esa reserva', 404);
        }
        $fechas = Estadia::validarFechas(is_string($ingreso) ? trim($ingreso) : '', is_string($egreso) ? trim($egreso) : '');
        if (isset($fechas['error'])) {
            return self::error($fechas['error'], 422);
        }
        return ['reserva_id' => $id, 'ingreso' => $fechas['ingreso'], 'egreso' => $fechas['egreso']];
    }

    //La reserva del huésped con lo pagado, o false si no existe o es de otro (la de otro "no existe": 404).
    //$bloquear: FOR UPDATE sobre la reserva y su unidad, dentro de una transacción.
    private static function reservaDelHuesped(int $huespedId, int $reservaId, bool $bloquear): array|false
    {
        $pdo = Conexion::obtener();
        $consulta = $pdo->prepare(
            'SELECT r.id, r.unidad_id, r.estado, r.bloqueo_expira_en, r.extiende_reserva_id, r.cambio_de_reserva_id,
                    r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.monto_faltante, r.fecha_cobro,
                    r.retencion_mas_de_30, r.retencion_de_15_a_30, r.retencion_menos_de_15
             FROM reservas r JOIN unidades u ON u.id = r.unidad_id
             WHERE r.id = ? AND r.huesped_id = ?' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$reservaId, $huespedId]);
        $reserva = $consulta->fetch();
        if ($reserva === false) {
            return false;
        }
        //lo pagado: la seña y el saldo de la reserva, y lo pagado en sus reservas de pago de cambios anteriores
        $consulta = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN g.reserva_id = ? AND g.tipo = 'sena' THEN g.monto_pesos ELSE 0 END), 0) AS sena,
                    COALESCE(SUM(CASE WHEN g.reserva_id = ? AND g.tipo = 'saldo' THEN g.monto_pesos ELSE 0 END), 0) AS saldo,
                    COALESCE(SUM(g.monto_pesos), 0) AS pagado
             FROM pagos g
             WHERE g.estado = 'confirmado' AND g.tipo IN ('sena', 'saldo')
               AND (g.reserva_id = ? OR g.reserva_id IN (SELECT id FROM reservas WHERE cambio_de_reserva_id = ? AND estado IN ('confirmada', 'finalizada')))"
        );
        $consulta->execute([$reservaId, $reservaId, $reservaId, $reservaId]);
        $pagos = $consulta->fetch();
        return $reserva + [
            'pagado_sena'  => number_format((float) $pagos['sena'], 2, '.', ''),
            'pagado_saldo' => number_format((float) $pagos['saldo'], 2, '.', ''),
            'pagado'       => number_format((float) $pagos['pagado'], 2, '.', ''),
        ];
    }

    //Las condiciones del pedido y la cotización. Devuelve ['cotizacion' => [...]] o ['error' => mensaje, 'codigo' => HTTP].
    private static function calcular(array $reserva, \DateTimeImmutable $ingreso, \DateTimeImmutable $egreso): array
    {
        $hoy = ValidadorFechas::hoy();
        if (($reserva['extiende_reserva_id'] ?? null) !== null || ($reserva['cambio_de_reserva_id'] ?? null) !== null) {
            return self::error('Las fechas se cambian en la reserva original', 409);
        }
        if (VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']) !== 'confirmada') {
            return self::error('Solo se pueden cambiar las fechas de una reserva confirmada', 409);
        }
        if ($reserva['fecha_ingreso'] <= $hoy->format('Y-m-d')) {
            return self::error('Las fechas se cambian hasta el día anterior al ingreso', 409);
        }
        $ingresoNuevo = $ingreso->format('Y-m-d');
        $egresoNuevo = $egreso->format('Y-m-d');
        if ($ingresoNuevo === $reserva['fecha_ingreso'] && $egresoNuevo === $reserva['fecha_egreso']) {
            return self::error('Esas son las fechas que ya tenés', 409);
        }

        $pdo = Conexion::obtener();
        $consulta = $pdo->prepare('SELECT 1 FROM reservas WHERE cambio_de_reserva_id = ? AND ' . VencimientoReserva::pendienteVigente() . ' LIMIT 1');
        $consulta->execute([$reserva['id']]);
        if ($consulta->fetchColumn() !== false) {
            return self::error('Ya tenés un cambio de fechas esperando el pago', 409);
        }

        //las noches de la propia reserva cuentan como libres; el mínimo de noches se exige como al reservar
        $estadia = Estadia::calcular((int) $reserva['unidad_id'], $ingreso, $egreso, true, null, (int) $reserva['id']);
        if (!$estadia['disponible']) {
            return self::error($estadia['motivo'], 409);
        }

        $fechaCobroActual = $reserva['fecha_cobro'] ?? Estadia::fechaCobro(ValidadorFechas::fecha($reserva['fecha_ingreso']))->format('Y-m-d');
        $fechaCobroNueva = Estadia::fechaCobro($ingreso)->format('Y-m-d');
        $tipo = self::tipo($reserva['fecha_ingreso'], $reserva['fecha_egreso'], $ingresoNuevo, $egresoNuevo);
        $nochesAntes = ValidadorFechas::noches(ValidadorFechas::fecha($reserva['fecha_ingreso']), ValidadorFechas::fecha($reserva['fecha_egreso']));
        $cuenta = self::cuenta([
            'tipo'                 => $tipo,
            'importe_anterior'     => $reserva['importe_total'],
            'importe_nuevo'        => $estadia['precio_total'],
            'noches_anteriores'    => $nochesAntes,
            'noches_nuevas'        => $estadia['noches'],
            'sena'                 => $reserva['pagado_sena'],
            'pagado'               => $reserva['pagado'],
            'porcentaje_retencion' => Devolucion::tramo($reserva + ['fecha_cobro' => $fechaCobroActual], $hoy)['porcentaje'],
            'saldo_pagado'         => bccomp($reserva['pagado_saldo'], '0', 2) > 0
                || ($reserva['monto_faltante'] !== null && bccomp($reserva['monto_faltante'], '0', 2) === 0),
            'cobro_nuevo_llego'    => $fechaCobroNueva <= $hoy->format('Y-m-d'),
        ]);
        if (isset($cuenta['error'])) {
            return self::error($cuenta['error'], 409);
        }

        return ['cotizacion' => [
            'reserva_id' => (int) $reserva['id'],
            'tipo'       => $tipo,
            'anterior'   => [
                'ingreso' => $reserva['fecha_ingreso'], 'egreso' => $reserva['fecha_egreso'], 'noches' => $nochesAntes,
                'importe_total' => $reserva['importe_total'], 'fecha_cobro' => $reserva['fecha_cobro'],
            ],
            'nuevo'      => [
                'ingreso' => $ingresoNuevo, 'egreso' => $egresoNuevo, 'noches' => $estadia['noches'],
                'importe_sin_descuento' => $estadia['importe_sin_descuento'],
                'porcentaje_descuento'  => bccomp($estadia['porcentaje_descuento'], '0', 2) > 0 ? $estadia['porcentaje_descuento'] : null,
                'importe_total' => $estadia['precio_total'], 'fecha_cobro' => $fechaCobroNueva,
            ],
            'diferencia'    => $cuenta['diferencia'],
            'pagado'        => $reserva['pagado'],
            'retencion'     => $cuenta['retencion'],
            'a_pagar_ahora' => $cuenta['a_pagar_ahora'],
            'devolucion'    => $cuenta['devolucion'],
            'saldo_nuevo'   => $cuenta['saldo_nuevo'],
            'se_paga_ahora' => $cuenta['se_paga_ahora'],
        ]];
    }

    //marcarVencidos para todas las reservas de un huésped (Mis reservas)
    private static function marcarVencidosDe(int $huespedId): void
    {
        Conexion::obtener()->prepare(
            "UPDATE cambios_de_fecha c JOIN reservas p ON p.id = c.reserva_pago_id
             SET c.estado = 'vencido'
             WHERE c.estado = 'pendiente_pago' AND p.huesped_id = ? AND p.estado <> 'confirmada' AND NOT " . VencimientoReserva::pendienteVigente('p')
        )->execute([$huespedId]);
    }

    private static function error(string $mensaje, int $codigo): array
    {
        return ['error' => $mensaje, 'codigo' => $codigo];
    }
}
