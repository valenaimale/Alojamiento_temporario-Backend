<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Autorizacion\PermisosUnidad;
use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\CambioDeFechas;
use App\Validacion\CancelacionConDevolucion;
use App\Validacion\Estadia;
use App\Validacion\ExcepcionDeCancelacion;
use App\Validacion\Extension;
use App\Validacion\Liquidacion;
use App\Validacion\NuevaReserva;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\VerificadorBlockchain;

//Las reservas de la plataforma (Épica 4). La reserva se crea 'pendiente' y guarda sus noches durante
//minutos_bloqueo_reserva, mientras el huésped paga la seña (PagosController). Pagada, pasa a 'confirmada';
//si no paga a tiempo, deja de ocupar y se ve 'expirada' (VencimientoReserva). La seña es de al menos el 1 % (decisión #52).
//Las reglas de las fechas, el precio y las noches ocupadas están en Estadia: las mismas que ve el huésped en el detalle.
class ReservasController
{
    //POST /reservas/crear: {"unidad_id", "ingreso", "egreso", "personas", "acepta_politica": true}
    //Reserva un huésped (o un propietario, que también es huésped) con el mail verificado.
    public function crear()
    {
        Autorizacion::requiere('huesped');
        Autorizacion::requiereMailVerificado();
        if (trim((string) ($_SESSION['usuario']['dni'] ?? '')) === '') {
            return Respuesta::error('Completá tu DNI para reservar');
        }
        $datos = Request::datosJson();

        $unidadId = Request::entero($datos['unidad_id'] ?? null);
        if ($unidadId === null) {
            return Respuesta::error('No encontramos ese alojamiento', 404);
        }
        $fechas = Estadia::validarFechas((string) ($datos['ingreso'] ?? ''), (string) ($datos['egreso'] ?? ''));
        if (isset($fechas['error'])) {
            return Respuesta::error($fechas['error']);
        }
        $personas = Request::entero($datos['personas'] ?? null, 1, 50);
        if ($personas === null) {
            return Respuesta::error('Indicá cuántas personas van a ser (de 1 a 50)');
        }
        if (($datos['acepta_politica'] ?? null) !== true) {
            return Respuesta::error('Para reservar tenés que aceptar la política de cancelación');
        }

        $pdo = Conexion::obtener();
        $pdo->beginTransaction();
        try {
            //Traba la fila de la unidad hasta el commit: si dos huéspedes reservan las mismas fechas a la vez,
            //el segundo espera al primero y recién ahí mira las noches ocupadas, así nunca hay dos reservas superpuestas.
            //Es la primera lectura de la transacción: las siguientes ya ven lo que guardó el primero.
            $consulta = $pdo->prepare(
                "SELECT id, propietario_id, nombre, capacidad, disponible, porcentaje_sena,
                        retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15
                 FROM unidades WHERE id = ? AND estado_publicacion = 'publicada'
                 FOR UPDATE"
            );
            $consulta->execute([$unidadId]);
            $unidad = $consulta->fetch();

            $problema = $this->problemaParaReservar($unidad, $personas);
            if ($problema === null) {
                $estadia = Estadia::calcular($unidadId, $fechas['ingreso'], $fechas['egreso']);
                if (!$estadia['disponible']) {
                    $problema = [$estadia['motivo'], 409];
                }
            }
            if ($problema !== null) {
                $pdo->rollBack();
                return Respuesta::error(...$problema);
            }

            //importe, seña y política se copian de la unidad: son las condiciones que el huésped acepta ahora.
            //"Ahora" en UTC como el servidor, calculado en PHP (la base local puede tener otra zona horaria).
            $ahora = VencimientoReserva::ahora();
            $sena = Estadia::senaAlReservar($estadia['precio_total'], $unidad['porcentaje_sena'], $fechas['ingreso']);//el total con 5 días o menos (#75)
            //Toda reserva nace pendiente y se confirma al pagar la seña (decisión #52: la seña es de al menos el 1 %).
            //Una seña de $0 no se podría pagar con el contrato, que rechaza los pagos sin ETH.
            if (bccomp($sena, '0', 2) <= 0) {
                $pdo->rollBack();
                return Respuesta::error('El total de la estadía es demasiado bajo para cobrar la seña', 422);
            }
            $estado = 'pendiente';
            $expiraEn = VencimientoReserva::vencimientoDesdeAhora();
            //quién reserva sale siempre de la sesión; lo que se copia de la unidad está en NuevaReserva (lo comparte
            //con cada unidad de una reserva grupal)
            $reservaId = NuevaReserva::insertar($unidad, (int) $_SESSION['usuario']['id'], $fechas['ingreso'], $fechas['egreso'],
                $personas, $estadia, $sena, $ahora, $expiraEn);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;//lo atrapa el router y responde 500
        }

        Respuesta::json([
            'ok'      => "Reservaste {$unidad['nombre']}: pagá la seña antes de las " . VencimientoReserva::horaArgentina($expiraEn) . ' para confirmarla',
            'reserva' => [
                'id'            => $reservaId,
                'estado'        => $estado,
                'ingreso'       => $fechas['ingreso']->format('Y-m-d'),
                'egreso'        => $fechas['egreso']->format('Y-m-d'),
                'noches'        => $estadia['noches'],
                'personas'      => $personas,
                'importe_sin_descuento' => $estadia['importe_sin_descuento'],
                'porcentaje_descuento'  => $estadia['porcentaje_descuento'],
                'importe_total' => $estadia['precio_total'],
                'importe_sena'  => $sena,
                'vence_en'      => VencimientoReserva::venceEnIso($estado, $expiraEn),
            ],
        ], 201);
    }

    //GET /reservas/mias: las reservas del huésped logueado (todas, también las canceladas y expiradas), de la más nueva
    //a la más vieja. Cada una con su alojamiento, si se puede pagar la seña o cancelar, y hasta cuándo se puede pagar.
    public function mias()
    {
        Autorizacion::requiere('huesped');

        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                    r.monto_faltante, r.fecha_cobro, r.cancelada_por, r.motivo_cancelacion, r.excepcion,
                    r.extiende_reserva_id, r.cambio_de_reserva_id, r.importe_sin_descuento, r.porcentaje_descuento, r.no_show_en, r.huesped_id,
                    r.grupo_id, ug.titulo AS grupo_titulo,
                    e.ingreso_en, e.egreso_en,
                    u.id AS unidad_id, u.nombre AS unidad_nombre, u.hora_check_in, u.hora_check_out,
                    l.nombre AS localidad, l.provincia, f.url AS foto_principal
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN localidades l ON l.id = u.localidad_id
             LEFT JOIN fotos_unidad f ON f.unidad_id = u.id AND f.orden = 0
             LEFT JOIN estadias e ON e.reserva_id = r.id
             LEFT JOIN grupos_reserva g ON g.id = r.grupo_id
             LEFT JOIN unidades_grupales ug ON ug.id = g.grupal_id
             WHERE r.huesped_id = ? AND r.cambio_de_reserva_id IS NULL
             ORDER BY r.fecha_ingreso DESC, r.id DESC'
        );
        $consulta->execute([$_SESSION['usuario']['id']]);

        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        //los cambios de fecha (RF-27): la reserva de pago de un cambio no viene suelta, sino dentro de la original
        $cambios = CambioDeFechas::deLasReservasDe((int) $_SESSION['usuario']['id']);
        $reservas = [];
        foreach ($consulta->fetchAll() as $fila) {
            $estado = VencimientoReserva::estadoVisible($fila['estado'], $fila['bloqueo_expira_en']);
            $cambioPendiente = $cambios['pendientes'][(int) $fila['id']] ?? null;
            $datos = $this->datosDe($fila);
            $datos['estado'] = $estado;//una pendiente vencida se ve expirada (la clave queda en su lugar)
            $reservas[] = $datos + [
                'vence_en'       => VencimientoReserva::venceEnIso($fila['estado'], $fila['bloqueo_expira_en']),
                'puede_pagar'    => $estado === 'pendiente',
                //una extensión paga no se cancela (#70)
                'puede_cancelar' => $estado === 'pendiente'
                    || ($estado === 'confirmada' && $fila['fecha_ingreso'] > $hoy && $fila['extiende_reserva_id'] === null),
                //extender la estadía (#70): la regla está en Extension; las extensiones apuntan a la reserva que extienden
                'puede_extender'      => Extension::puedeExtender($fila),
                'extiende_reserva_id' => $fila['extiende_reserva_id'] === null ? null : (int) $fila['extiende_reserva_id'],
                //cambiar las fechas (RF-27, docs/api/cambio-de-fechas.md): si se puede, el cambio esperando el pago y los aplicados
                'puede_cambiar_fechas' => CambioDeFechas::puedeCambiar(['estado' => $estado] + $fila, $cambioPendiente !== null),
                'cambio_pendiente'     => $cambioPendiente,
                'cambios_de_fecha'     => $cambios['aplicados'][(int) $fila['id']] ?? [],
                //la reserva grupal de la que es parte (US4.4), o null: la seña y el saldo se pagan con las demás del grupo
                //(/pagos/grupo/...), y se cancela por separado como cualquier reserva
                'grupo'               => $fila['grupo_id'] === null ? null : [
                    'id'     => (int) $fila['grupo_id'],
                    'titulo' => $fila['grupo_titulo'],//null si el administrador borró la unidad grupal
                ],
                //el descuento por estadía larga (#69); null si no tuvo
                'descuento'           => bccomp($fila['porcentaje_descuento'], '0', 2) > 0 ? [
                    'porcentaje'            => $fila['porcentaje_descuento'],
                    'importe_sin_descuento' => $fila['importe_sin_descuento'],
                ] : null,
                //el no-show (#67): cuándo lo marcó el sistema y la excepción del propietario, si la dio; null si no es no-show
                'no_show'             => $estado !== 'no_show' ? null : [
                    'en'        => str_replace(' ', 'T', $fila['no_show_en']) . 'Z',
                    'excepcion' => $fila['excepcion'],
                ],
                //el saldo (L2-6): lo que falta pagar y hasta cuándo (null en las reservas anteriores al cobro)
                'saldo'             => $fila['monto_faltante'],
                'fecha_cobro'       => $fila['fecha_cobro'],
                'puede_pagar_saldo' => $estado === 'confirmada' && $fila['monto_faltante'] !== null && bccomp($fila['monto_faltante'], '0', 2) > 0,
                //quién la canceló y por qué (#63), y la excepción que le dio el propietario (#65); null si no está cancelada
                'cancelacion'       => $estado !== 'cancelada' ? null : [
                    'por'       => $fila['cancelada_por'],
                    'motivo'    => $fila['motivo_cancelacion'],
                    'excepcion' => $fila['excepcion'],
                ],
                'alojamiento'    => [
                    'id'             => (int) $fila['unidad_id'],
                    'nombre'         => $fila['unidad_nombre'],
                    'localidad'      => $fila['localidad'],
                    'provincia'      => $fila['provincia'],
                    //desde qué hora puede entrar y hasta cuál quedarse: lo mismo que dice el mail de la reserva
                    'hora_check_in'  => substr($fila['hora_check_in'], 0, 5),
                    'hora_check_out' => substr($fila['hora_check_out'], 0, 5),
                    'foto_principal' => $fila['foto_principal'],
                ],
            ];
        }

        Respuesta::json(['reservas' => $reservas]);
    }

    //GET /reservas/cancelacion?reserva_id=12: cuánto se le devolvería al huésped si cancela ahora, según el tramo
    //de la política (L2-3: lo ve antes de confirmar). No cambia nada.
    public function cancelacion()
    {
        Autorizacion::requiere('huesped');

        $reserva = $this->reservaParaCancelar(Request::parametroGet('reserva_id'));
        if ($reserva === false) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        $problema = $this->problemaParaCancelar($reserva);
        if ($problema !== null) {
            return Respuesta::error(...$problema);
        }

        Respuesta::json([
            'reserva_id' => (int) $reserva['id'],
            'estado'     => VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']),
        ] + $this->datosDevolucion($this->devolucionDe($reserva)));
    }

    //POST /reservas/cancelar: {"reserva_id"}. El huésped cancela su reserva y las noches quedan libres.
    //  - pendiente: todavía no pagó nada, no hay devolución.
    //  - confirmada (antes del ingreso): se retiene el % de la seña del tramo y se le devuelve el resto, más el saldo
    //    si ya lo pagó (Devolucion). La devolución la manda la plataforma al contrato con devolver(...) (FirmadorPagos)
    //    y queda en pagos con tipo 'devolucion'. Antes se le avisa al propietario (L2-18).
    //La reserva se cancela primero y la devolución se manda después: si la red falla, la reserva queda cancelada igual
    //y la devolución queda 'pendiente', sin tx_hash, para reintentarla.
    public function cancelar()
    {
        Autorizacion::requiere('huesped');
        $datos = Request::datosJson();

        $reserva = $this->reservaParaCancelar($datos['reserva_id'] ?? null);
        if ($reserva === false) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        $problema = $this->problemaParaCancelar($reserva);
        if ($problema !== null) {
            return Respuesta::error(...$problema);
        }

        if (VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']) === 'pendiente') {
            //UPDATE condicional: si llegan dos pedidos juntos, o se paga la seña al mismo tiempo, solo cambia si sigue pendiente
            if (CancelacionConDevolucion::marcarCancelada((int) $reserva['id'], 'huesped', null, VencimientoReserva::pendienteVigente()) === 0) {
                return Respuesta::error('La reserva cambió mientras la cancelabas: actualizá la página', 409);
            }
            Respuesta::json(['ok' => 'Cancelaste la reserva: esas noches quedaron libres']);
            return;
        }

        //La cancelación con devolución es la misma que la automática del saldo vencido (CancelacionConDevolucion).
        //Al trabar la reserva se vuelve a mirar que siga siendo del huésped y cancelable.
        $resultado = CancelacionConDevolucion::cancelar((int) $reserva['id'], fn (array $trabada) =>
            (int) $trabada['huesped_id'] === (int) $_SESSION['usuario']['id'] && $this->problemaParaCancelar($trabada) === null);
        if ($resultado === null) {
            return Respuesta::error('La reserva cambió mientras la cancelabas: actualizá la página', 409);
        }
        ['devolucion' => $devolucion, 'pago_id' => $pagoId, 'envio' => $envio, 'red' => $red] = $resultado;
        $enCamino = $pagoId !== null && ($envio === null || !$envio->confirmada);

        $monto = '$' . number_format((float) $devolucion['devolucion'], 2, ',', '.');
        $ok = match (true) {
            $pagoId === null => 'Cancelaste la reserva: esas noches quedaron libres. Según la política de cancelación, no corresponde devolución',
            $enCamino        => "Cancelaste la reserva: esas noches quedaron libres. La devolución de $monto está en proceso: te avisamos por mail",
            default          => "Cancelaste la reserva: esas noches quedaron libres. Te devolvimos $monto a tu billetera",
        };
        Respuesta::json([
            'ok'         => $ok,
            'devolucion' => $this->datosDevolucion($devolucion) + [
                'estado'  => $pagoId === null ? null : ($envio !== null && $envio->confirmada ? 'confirmado' : 'pendiente'),
                'tx_hash' => $envio?->txHash,
                //la red de la devolución: con 84532 (Base Sepolia) el front enlaza la transacción en BaseScan
                'red'      => $pagoId === null ? null : $red,
                'simulado' => $pagoId === null ? null : $red !== VerificadorBlockchain::RED_BASE_SEPOLIA,
            ],
        ]);
    }

    //GET /unidades/reservas?id=5: las reservas en curso y próximas de una unidad (pendientes y confirmadas),
    //de la más cercana a la más lejana. Las ven el propietario y el administrador asignado.
    //Del huésped va solo el nombre.
    public function deLaUnidad()
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::parametroGet('id'));//si no puede, responde y corta acá

        //"en curso y próximas": el egreso es de hoy en adelante (hoy en Argentina, calculado en PHP)
        $consulta = Conexion::obtener()->prepare(
            "SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                    r.extiende_reserva_id, r.grupo_id, h.nombre AS huesped
             FROM reservas r
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.unidad_id = ? AND " . VencimientoReserva::ocupaNoches('r') . " AND r.fecha_egreso >= ?
               AND r.cambio_de_reserva_id IS NULL
             ORDER BY r.fecha_ingreso, r.id"
        );
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        $consulta->execute([$unidad['id'], $hoy]);

        $reservas = [];
        foreach ($consulta->fetchAll() as $fila) {
            $esExtension = $fila['extiende_reserva_id'] !== null;
            $reservas[] = $this->datosDe($fila) + [
                'huesped'        => $fila['huesped'],
                //una extensión (#70) apunta a la reserva que extiende; null si no es una extensión
                'extiende_reserva_id' => $esExtension ? (int) $fila['extiende_reserva_id'] : null,
                //si es parte de una reserva grupal (US4.4). El administrador ve además con qué otras unidades se reservó;
                //el propietario no, porque pueden ser de otros dueños
                'grupal'         => $fila['grupo_id'] !== null,
                'grupo_unidades' => $fila['grupo_id'] === null || $unidad['es_propietario'] ? null
                    : $this->otrasDelGrupo((int) $fila['grupo_id'], (int) $fila['id']),
                //solo el propietario cancela (#66): una pendiente sin vencer o una confirmada antes del ingreso,
                //salvo una extensión paga, que no se cancela (#70)
                'puede_cancelar' => $unidad['es_propietario']
                    && ($fila['estado'] === 'pendiente' || ($fila['fecha_ingreso'] > $hoy && !$esExtension)),
            ];
        }

        //Al propietario, además, las que canceló el huésped (o la plataforma) y los no-show (#67) de las últimas 48 hs,
        //para darle una excepción (#64). El administrador no las ve: no puede darla.
        //'motivo': 'cancelacion' o 'no_show'; 'cancelada_en': el momento de la cancelación o del no-show.
        $canceladas = [];
        if ($unidad['es_propietario']) {
            $horas = Liquidacion::HORAS_EXCEPCION;
            $consulta = Conexion::obtener()->prepare(
                "SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                        r.cancelada_en, r.cancelada_por, r.no_show_en, r.excepcion, r.excepcion_en, h.nombre AS huesped,
                        EXISTS (SELECT 1 FROM liquidaciones q WHERE q.reserva_id = r.id) AS liquidada
                 FROM reservas r
                 JOIN usuarios h ON h.id = r.huesped_id
                 WHERE r.unidad_id = ? AND r.cambio_de_reserva_id IS NULL
                   AND ((r.estado = 'cancelada' AND r.cancelada_por IN ('huesped', 'plataforma')
                         AND r.cancelada_en > UTC_TIMESTAMP() - INTERVAL $horas HOUR)
                     OR (r.estado = 'no_show' AND r.no_show_en > UTC_TIMESTAMP() - INTERVAL $horas HOUR))
                 ORDER BY COALESCE(r.cancelada_en, r.no_show_en) DESC"
            );
            $consulta->execute([$unidad['id']]);
            foreach ($consulta->fetchAll() as $fila) {
                $noShow = $fila['estado'] === 'no_show';
                $canceladas[] = $this->datosDe($fila) + [
                    'huesped'       => $fila['huesped'],
                    'motivo'        => $noShow ? 'no_show' : 'cancelacion',
                    'cancelada_por' => $fila['cancelada_por'],//null en un no-show
                    'cancelada_en'  => str_replace(' ', 'T', $noShow ? $fila['no_show_en'] : $fila['cancelada_en']) . 'Z',
                    'excepcion'     => ExcepcionDeCancelacion::estado($fila),
                ];
            }
        }

        Respuesta::json(['reservas' => $reservas, 'canceladas' => $canceladas]);
    }

    //Los nombres de las otras unidades de una reserva grupal, para el administrador
    private function otrasDelGrupo(int $grupoId, int $reservaId): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT u.nombre FROM reservas r JOIN unidades u ON u.id = r.unidad_id WHERE r.grupo_id = ? AND r.id <> ? ORDER BY r.id'
        );
        $consulta->execute([$grupoId, $reservaId]);
        return $consulta->fetchAll(\PDO::FETCH_COLUMN);
    }

    //Los datos de una reserva como los devuelve la API (los mismos en todas las listas)
    //La reserva del huésped logueado con lo que hace falta para cancelarla (la política que aceptó, la unidad y su
    //propietario), o false si no existe o es de otro: la de otro huésped "no existe" (404), así nadie averigua
    //reservas ajenas probando números. $bloquear: FOR UPDATE, dentro de una transacción.
    private function reservaParaCancelar(mixed $id, bool $bloquear = false): array|false
    {
        $reservaId = Request::entero($id);
        if ($reservaId === null) {
            return false;
        }
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.fecha_cobro, r.extiende_reserva_id,
                    r.retencion_mas_de_30, r.retencion_de_15_a_30, r.retencion_menos_de_15,
                    u.nombre AS unidad_nombre, p.id AS propietario_id, p.nombre AS propietario_nombre, p.mail AS propietario_mail
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios p ON p.id = u.propietario_id
             WHERE r.id = ? AND r.huesped_id = ?' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$reservaId, $_SESSION['usuario']['id']]);
        return $consulta->fetch();
    }

    //Por qué no se puede cancelar esa reserva, como [mensaje, código HTTP], o null si se puede.
    //Se cancela una pendiente sin vencer o una confirmada antes del día del ingreso.
    private function problemaParaCancelar(array $reserva): ?array
    {
        return CancelacionConDevolucion::problema($reserva);
    }

    //Cuánto se retiene y cuánto se devuelve si se cancela hoy (Devolucion), con los pagos confirmados de la reserva.
    //Una pendiente no tiene pagos: no se devuelve nada.
    private function devolucionDe(array $reserva): array
    {
        return CancelacionConDevolucion::devolucion($reserva);
    }

    //Lo que ve el huésped de una devolución (sin la billetera ni el tipo de cambio)
    private function datosDevolucion(array $devolucion): array
    {
        return [
            'tramo'                => $devolucion['tramo'],
            'dias_hasta_cobro'     => $devolucion['dias_hasta_cobro'],
            'porcentaje_retencion' => $devolucion['porcentaje_retencion'],
            'pagado'               => ['sena' => $devolucion['pagado_sena'], 'saldo' => $devolucion['pagado_saldo']],
            'retencion'            => $devolucion['retencion'],
            'devolucion'           => $devolucion['devolucion'],
            'devolucion_wei'       => $devolucion['devolucion_wei'],//texto, como monto_wei
        ];
    }

    private function datosDe(array $fila): array
    {
        return [
            'id'            => (int) $fila['id'],
            'estado'        => $fila['estado'],
            'ingreso'       => $fila['fecha_ingreso'],
            'egreso'        => $fila['fecha_egreso'],
            'noches'        => ValidadorFechas::noches(ValidadorFechas::fecha($fila['fecha_ingreso']), ValidadorFechas::fecha($fila['fecha_egreso'])),
            'personas'      => (int) $fila['cantidad_personas'],
            'importe_total' => $fila['importe_total'],
            'importe_sena'  => $fila['importe_sena'],
        ];
    }

    //Por qué no se puede reservar esa unidad, como [mensaje, código HTTP], o null si se puede.
    //Una unidad sin publicar "no existe" para el huésped (404), igual que en el detalle.
    private function problemaParaReservar(array|false $unidad, int $personas): ?array
    {
        if ($unidad === false) {
            return ['No encontramos ese alojamiento', 404];
        }
        if ((int) $unidad['propietario_id'] === (int) $_SESSION['usuario']['id']) {
            return ['No podés reservar tu propia unidad', 422];
        }
        if (!$unidad['disponible']) {
            return ['Este alojamiento no se puede reservar por ahora', 409];
        }
        if ($personas > (int) $unidad['capacidad']) {
            return ["Tiene lugar para {$unidad['capacidad']} personas", 422];
        }
        return null;
    }
}
