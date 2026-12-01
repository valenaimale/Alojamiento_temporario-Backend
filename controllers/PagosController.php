<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Database\Conexion;
use App\Mail\AvisoPagoMail;
use App\Mail\ReservaNuevaMail;
use App\Repository\ReservaRepository;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\CambioDeFechas;
use App\Validacion\CobroDelSaldo;
use App\Validacion\Extension;
use App\Validacion\ResultadoVerificacion;
use App\Validacion\TipoDeCambio;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\Verificadores;

//Los pagos de una reserva: la seña (L2-28) y el saldo (L2-6), con el aviso si fallan (L2-30, RF-26).
//Plan de la entrega del 80 %, Rol 2.
//El huésped paga desde su billetera llamando a pagarSena(reservaId) o pagarSaldo(reservaId) del contrato (el ETH queda
//retenido ahí) y el front le pasa al back el hash de la transacción. El back la verifica (VerificadorPagos: hoy simulado,
//después Blockchain.php) y la guarda en pagos (tabla de crear_tabla_pagos):
//  - la seña confirma la reserva. Se paga solo mientras la reserva pendiente guarda sus noches (bloqueo_expira_en,
//    VencimientoReserva): pasado ese plazo ya no.
//  - el saldo (reservas.monto_faltante) se paga con la reserva confirmada, hasta su fecha_cobro. Al pagarlo,
//    monto_faltante queda en 0.
//Los montos se cobran en wei: los pesos pasados con el tipo de cambio fijo pesos_por_eth (TipoDeCambio).
//Una extensión de la estadía (decisión #70) se paga igual que una seña, entera (porcentaje_sena 100) y sin saldo, mientras
//la estadía sigue en curso (Extension::problemaParaPagar). Al confirmarse queda confirmada, como cualquier seña.
//La reserva de pago de un cambio de fechas (RF-27) se paga igual, y al confirmarse se aplica el cambio en la original
//(CambioDeFechas::aplicarPagado, en la misma transacción).
class PagosController
{
    private const SENA = 'sena';
    private const SALDO = 'saldo';
    private const NOMBRES = [self::SENA => 'de la seña', self::SALDO => 'del saldo'];//"el pago de la seña", "el pago del saldo"

    //GET /pagos/sena?reserva_id=12: el monto de la seña (en pesos y en wei), hasta cuándo se puede pagar
    //y los datos que necesita el front para armar la transacción.
    public function sena()
    {
        $this->datosParaPagar(self::SENA);
    }

    //GET /pagos/saldo?reserva_id=12: lo mismo para el saldo, con su fecha de cobro
    public function saldo()
    {
        $this->datosParaPagar(self::SALDO);
    }

    //POST /pagos/confirmar: {"reserva_id", "tx_hash", "tipo"?}. Verifica la transacción de un pago:
    //  - confirmada: guarda el pago; la seña confirma la reserva y el saldo la deja sin nada que pagar (200)
    //  - todavía no está en un bloque: no guarda nada, el front vuelve a preguntar (202)
    //  - fallida: guarda el intento, le avisa al huésped por mail y responde por qué (402). Puede volver a pagar.
    //"tipo" (sena o saldo) es opcional: si no viene, una reserva pendiente paga la seña y una confirmada el saldo.
    public function confirmar()
    {
        Autorizacion::requiere('huesped');
        $datos = Request::datosJson();

        $pedido = $this->pedidoDeConfirmacion($datos);
        if ($pedido === null) {
            return;//el pedido no es válido: pedidoDeConfirmacion ya respondió
        }

        $pago = $this->registrarPago($pedido['tx_hash'], $pedido['tipo'], $datos['reserva_id'] ?? null);
        if ($pago === null) {
            return;//no se pudo pagar: registrarPago ya respondió el error o el 202
        }

        if ($pago['confirmado']) {
            $this->responderConfirmado($pago);
            return;
        }
        $this->responderFallido($pago);
    }

    //Lo que manda el front: el hash de la transacción y, si viene, el tipo de pago.
    //Devuelve ['tx_hash', 'tipo'] ('tipo' en null si no vino) o null si ya respondió el error.
    private function pedidoDeConfirmacion(array $datos): ?array
    {
        $txHash = $datos['tx_hash'] ?? null;
        if (!is_string($txHash) || preg_match('/^0x[0-9a-fA-F]{64}$/', $txHash) !== 1) {
            Respuesta::error('El hash de la transacción no es válido');
            return null;
        }
        $tipo = $datos['tipo'] ?? null;
        if ($tipo !== null && !isset(self::NOMBRES[$tipo])) {
            Respuesta::error('El tipo de pago tiene que ser sena o saldo');
            return null;
        }
        return ['tx_hash' => strtolower($txHash), 'tipo' => $tipo];//el mismo hash en mayúsculas es la misma transacción
    }

    //Verifica la transacción y guarda el pago, todo dentro de una transacción de base.
    //Devuelve lo que necesitan el aviso y la respuesta, o null si no se pudo pagar: en ese caso ya respondió
    //(el error, o el 202 de la transacción que todavía no está en un bloque).
    private function registrarPago(string $txHash, ?string $tipoPedido, mixed $reservaId): ?array
    {
        $pdo = Conexion::obtener();
        $pdo->beginTransaction();
        try {
            //Traba la reserva hasta el commit: si llegan dos confirmaciones juntas, la segunda espera y ve la reserva
            //ya pagada (así nunca hay dos pagos confirmados de lo mismo). Mientras tanto se consulta la red:
            //con el verificador real conviene que tarde poco, con un timeout.
            //Si es una extensión, primero se traba su reserva original, en el mismo orden que el egreso (Extension::trabarOriginal)
            $reserva = $this->reservaDelHuesped($reservaId, true);
            if ($reserva === false) {
                $pdo->rollBack();
                Respuesta::error('No encontramos esa reserva', 404);
                return null;
            }
            $tipo = $tipoPedido ?? ($reserva['estado'] === 'pendiente' ? self::SENA : self::SALDO);

            $problema = $this->problemaParaPagar($tipo, $reserva);
            if ($problema !== null) {
                $this->cerrarSinPagar($pdo, $reserva);
                Respuesta::error(...$problema);
                return null;
            }
            $yaUsado = $this->problemaDelTxHash($pdo, $txHash, (int) $reserva['id']);
            if ($yaUsado !== null) {
                $pdo->rollBack();
                Respuesta::error(...$yaUsado);
                return null;
            }

            $montoPesos = $this->monto($tipo, $reserva);
            $pesosPorEth = TipoDeCambio::pesosPorEth();
            $montoWei = TipoDeCambio::aWei($montoPesos, $pesosPorEth);
            $verificador = Verificadores::configurado();
            $resultado = $verificador->verificar($txHash, (int) $reserva['id'], $tipo, $montoWei);

            if ($resultado->estado === ResultadoVerificacion::PENDIENTE) {
                $pdo->rollBack();
                Respuesta::json(['pendiente' => true, 'mensaje' => 'La transacción todavía no se confirmó en la red. Esperá unos segundos y volvé a intentar'], 202);
                return null;
            }

            $confirmado = $resultado->estado === ResultadoVerificacion::CONFIRMADO;
            //se guarda lo que entró de verdad al contrato (puede ser un poco más que lo pedido): las devoluciones se
            //calculan sobre eso (decisión #32)
            if ($confirmado && $resultado->montoWei !== null) {
                $montoWei = $resultado->montoWei;
            }
            $pago = [
                'reserva'       => $reserva,
                'tipo'          => $tipo,
                'confirmado'    => $confirmado,
                'estado'        => $resultado->estado,
                'motivo'        => $resultado->motivo,
                'billetera'     => $resultado->billetera,
                'monto_pesos'   => $montoPesos,
                'monto_wei'     => $montoWei,
                'pesos_por_eth' => $pesosPorEth,
                'tx_hash'       => $txHash,
                'red'           => $verificador->red(),
            ];
            $pago['cambio_aplicado'] = $this->anotarPago($pdo, $pago);
            $pdo->commit();
            return $pago;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            //23000: otra petición guardó la misma transacción al mismo tiempo (tx_hash y billetera son únicos)
            if ($e->getCode() === '23000') {
                Respuesta::error('Esa transacción ya se usó para otro pago', 409);
                return null;
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;//lo atrapa el router y responde 500
        }
    }

    //Cierra la transacción cuando no se va a pagar: si a la reserva se le venció el plazo de la seña, la deja
    //'expirada' (y para eso commitea); si no, no cambia nada.
    private function cerrarSinPagar(\PDO $pdo, array $reserva): void
    {
        if (!VencimientoReserva::vencida($reserva['estado'], $reserva['bloqueo_expira_en'])) {
            $pdo->rollBack();
            return;
        }
        ReservaRepository::marcarExpirada((int) $reserva['id']);
        $pdo->commit();
    }

    //Una transacción paga una sola cosa (la base solo lo asegura por billetera: acá, para cualquiera).
    //Devuelve [mensaje, código HTTP] si ese hash ya se usó, o null si está libre.
    private function problemaDelTxHash(\PDO $pdo, string $txHash, int $reservaId): ?array
    {
        $consulta = $pdo->prepare('SELECT reserva_id, estado FROM pagos WHERE tx_hash = ? LIMIT 1');
        $consulta->execute([$txHash]);
        $usado = $consulta->fetch();
        if ($usado === false) {
            return null;
        }
        return [
            $usado['estado'] === 'fallido' && (int) $usado['reserva_id'] === $reservaId
                ? 'Esa transacción ya falló: tenés que pagar de nuevo'
                : 'Esa transacción ya se usó para otro pago',
            409,
        ];
    }

    //Anota el pago en la tabla pagos y, si se confirmó, deja la reserva como corresponde: la seña la confirma
    //(y si era la reserva de pago de un cambio de fechas, aplica el cambio en la original) y el saldo la deja
    //sin nada que pagar. Devuelve el id del cambio de fechas aplicado, o null si no había ninguno.
    private function anotarPago(\PDO $pdo, array $pago): ?int
    {
        //un intento fallido se guarda si se sabe quién lo pagó (pagos.billetera es obligatoria);
        //una transacción que ni existe no deja rastro, solo el aviso
        if ($pago['billetera'] !== null) {
            $ahora = VencimientoReserva::ahora();
            $pdo->prepare(
                'INSERT INTO pagos (reserva_id, tipo, monto_pesos, monto_wei, pesos_por_eth, billetera, red, tx_hash, estado, creado_en, confirmado_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $pago['reserva']['id'], $pago['tipo'], $pago['monto_pesos'], $pago['monto_wei'], $pago['pesos_por_eth'],
                strtolower($pago['billetera']), $pago['red'], $pago['tx_hash'], $pago['estado'],
                $ahora, $pago['confirmado'] ? $ahora : null,
            ]);
        }
        if (!$pago['confirmado']) {
            return null;
        }
        $reservaId = (int) $pago['reserva']['id'];
        if ($pago['tipo'] === self::SENA) {
            ReservaRepository::confirmar($reservaId);
            return CambioDeFechas::aplicarPagado($reservaId);
        }
        ReservaRepository::limpiarSaldo($reservaId);
        return null;
    }

    //Los horarios de la unidad de la reserva, para los mails: desde qué hora puede entrar y hasta cuándo quedarse
    private static function horariosDe(array $reserva): array
    {
        return ['check_in' => substr($reserva['hora_check_in'], 0, 5), 'check_out' => substr($reserva['hora_check_out'], 0, 5)];
    }

    //El pago entró: le avisa por mail al huésped (y al propietario, si es un cambio de fechas, una extensión o una
    //reserva nueva) y responde 200.
    private function responderConfirmado(array $pago): void
    {
        $reserva = $pago['reserva'];
        $huesped = $_SESSION['usuario'];
        $unidad = $reserva['unidad_nombre'];

        if ($pago['cambio_aplicado'] !== null) {
            CambioDeFechas::avisarAplicado($pago['cambio_aplicado']);//al huésped y al propietario
            $ok = "Pagaste el cambio de fechas: tu estadía en $unidad es del " . ValidadorFechas::fecha($reserva['fecha_ingreso'])->format('d/m/Y')
                . ' al ' . ValidadorFechas::fecha($reserva['fecha_egreso'])->format('d/m/Y');
        } elseif ($reserva['extiende_reserva_id'] !== null) {
            Extension::avisarConfirmada((int) $reserva['id']);//al huésped y al propietario
            $ok = "Pagaste la extensión: tu estadía en $unidad sigue hasta el " . ValidadorFechas::fecha($reserva['fecha_egreso'])->format('d/m/Y');
        } elseif ($pago['tipo'] === self::SENA) {
            //reservó con 5 días o menos y la seña fue el total (#75)
            $pagoTotal = $reserva['monto_faltante'] !== null && bccomp($reserva['monto_faltante'], '0', 2) === 0;
            //decisiones #23 y #75: desde la seña se le avisa hasta cuándo puede pagar el saldo y qué pasa si no lo paga
            AvisoPagoMail::senaConfirmada($huesped, $unidad, $reserva['fecha_ingreso'], $reserva['fecha_egreso'], $pago['monto_pesos'], $this->saldoDelAviso($reserva), $pagoTotal, self::horariosDe($reserva));
            ReservaNuevaMail::avisar([(int) $reserva['id']]);//al propietario y a su administrador: entró una reserva
            $ok = $pagoTotal
                ? "Pagaste el total: tu reserva en $unidad está confirmada y paga"
                : "Pagaste la seña: tu reserva en $unidad está confirmada";
        } else {
            AvisoPagoMail::saldoConfirmado($huesped, $unidad, $reserva['fecha_ingreso'], $pago['monto_pesos'], self::horariosDe($reserva));
            $ok = "Pagaste el saldo: tu reserva en $unidad está paga";
        }

        Respuesta::json([
            'ok'      => $ok,
            'tipo'    => $pago['tipo'],
            'reserva' => ['id' => (int) $reserva['id'], 'estado' => 'confirmada'],
            'pago'    => ['monto_pesos' => $pago['monto_pesos'], 'monto_wei' => $pago['monto_wei'], 'tx_hash' => $pago['tx_hash'], 'red' => $pago['red']],
        ]);
    }

    //Lo que falta pagar, para el mail de la seña (decisiones #23 y #75): null si ya está todo pagado o la reserva no tiene fecha de cobro.
    private function saldoDelAviso(array $reserva): ?array
    {
        $limite = $this->limiteDelSaldo($reserva);
        if ($limite === null || bccomp($reserva['monto_faltante'], '0', 2) <= 0) {
            return null;
        }
        return ['monto' => $reserva['monto_faltante'], 'fecha_cobro' => $reserva['fecha_cobro'], 'limite' => $limite,
                'retencion' => $reserva['retencion_menos_de_15']];
    }

    //El pago falló (L2-30 / RF-26): le avisa por mail al huésped y responde 402 con el motivo y hasta cuándo puede
    //volver a pagar. El motivo no se guarda: pagos no tiene dónde, va en la respuesta y en el mail.
    private function responderFallido(array $pago): void
    {
        $reserva = $pago['reserva'];
        $huesped = $_SESSION['usuario'];
        $unidad = $reserva['unidad_nombre'];
        $motivo = $pago['motivo'];

        if ($pago['tipo'] === self::SENA) {
            AvisoPagoMail::senaFallida($huesped, $unidad, $motivo, $reserva['bloqueo_expira_en']);
            $plazo = $reserva['bloqueo_expira_en'] === null
                ? ''
                : ' Podés pagar de nuevo hasta las ' . VencimientoReserva::horaArgentina($reserva['bloqueo_expira_en']);
            $extra = ['vence_en' => VencimientoReserva::venceEnIso($reserva['estado'], $reserva['bloqueo_expira_en'])];
        } else {
            AvisoPagoMail::saldoFallido($huesped, $unidad, $motivo, $this->limiteDelSaldo($reserva));
            $plazo = ' ' . $this->plazoDelSaldo($reserva);
            $extra = ['fecha_cobro' => $reserva['fecha_cobro'], 'limite_pago' => $this->limiteDelSaldo($reserva)];
        }

        Respuesta::json([
            'error'  => 'No pudimos confirmar el pago ' . self::NOMBRES[$pago['tipo']] . ": {$motivo}.{$plazo}",
            'tipo'   => $pago['tipo'],
            'motivo' => $motivo,
        ] + $extra, 402);
    }

    //Responde lo que necesita el front para pagar la seña o el saldo de una reserva del huésped logueado
    private function datosParaPagar(string $tipo)
    {
        Autorizacion::requiere('huesped');

        $reserva = $this->reservaDelHuesped(Request::parametroGet('reserva_id'));
        if ($reserva === false) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        $problema = $this->problemaParaPagar($tipo, $reserva);
        if ($problema !== null) {
            return Respuesta::error(...$problema);
        }
        //Sin días de gracia (#75): pasado el último día ya no se arma un pago nuevo del saldo; la reserva se cancela sola.
        //Solo acá, al pedir los datos: si firmó la transacción antes y se confirma después, se registra igual.
        $limite = $tipo === self::SALDO ? $this->limiteDelSaldo($reserva) : null;
        if ($limite !== null && $limite < ValidadorFechas::hoy()->format('Y-m-d')) {
            return Respuesta::error('Se venció el plazo para pagar el saldo (era hasta el '
                . ValidadorFechas::fecha($limite)->format('d/m/Y') . '): la reserva se cancela sola', 409);
        }

        $montoPesos = $this->monto($tipo, $reserva);
        $pesosPorEth = TipoDeCambio::pesosPorEth();
        $montoWei = TipoDeCambio::aWei($montoPesos, $pesosPorEth);
        $verificador = Verificadores::configurado();

        $plazo = $tipo === self::SENA
            ? ['vence_en' => VencimientoReserva::venceEnIso($reserva['estado'], $reserva['bloqueo_expira_en'])]
            : ['fecha_cobro' => $reserva['fecha_cobro'], 'vencido' => $this->saldoVencido($reserva['fecha_cobro']),
               'limite_pago' => $this->limiteDelSaldo($reserva)];//el último día para pagarlo (decisión #23)

        Respuesta::json([
            'reserva_id'    => (int) $reserva['id'],
            'tipo'          => $tipo,
            'monto_pesos'   => $montoPesos,
            'monto_wei'     => $montoWei,//texto: no entra en un número de JavaScript sin perder precisión
            'pesos_por_eth' => $pesosPorEth,
            'red'           => $verificador->red(),//chain id
        ] + $plazo + [
            'pago'          => $verificador->datosParaPagar((int) $reserva['id'], $tipo, $montoWei),
        ]);
    }

    //La reserva del huésped logueado, con el nombre de la unidad, o false si no existe o es de otro
    //(la de otro huésped "no existe": así nadie averigua reservas ajenas probando números).
    //$bloquear: FOR UPDATE, dentro de una transacción (si es una extensión, traba antes su reserva original).
    private function reservaDelHuesped(mixed $id, bool $bloquear = false): array|false
    {
        $reservaId = Request::entero($id);
        if ($reservaId === null) {
            return false;
        }
        if ($bloquear) {
            Extension::trabarOriginal((int) $_SESSION['usuario']['id'], $reservaId);
            CambioDeFechas::trabarOriginal((int) $_SESSION['usuario']['id'], $reservaId);
        }
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.extiende_reserva_id, r.cambio_de_reserva_id, r.importe_sena, r.monto_faltante, r.fecha_cobro, r.retencion_menos_de_15,
                    r.fecha_ingreso, r.fecha_egreso, r.grupo_id, u.nombre AS unidad_nombre, u.hora_check_in, u.hora_check_out
             FROM reservas r JOIN unidades u ON u.id = r.unidad_id
             WHERE r.id = ? AND r.huesped_id = ?' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$reservaId, $_SESSION['usuario']['id']]);
        return $consulta->fetch();
    }

    //Cuánto se paga, en pesos con 2 decimales: la seña o lo que falta del total
    private function monto(string $tipo, array $reserva): string
    {
        return $tipo === self::SENA ? $reserva['importe_sena'] : $reserva['monto_faltante'];
    }

    //Por qué no se puede pagar la seña o el saldo de esa reserva, como [mensaje, código HTTP], o null si se puede
    private function problemaParaPagar(string $tipo, array $reserva): ?array
    {
        //una unidad de una reserva grupal se paga con las demás, en una sola transacción (ReservasGrupalesController)
        if ($reserva['grupo_id'] !== null) {
            return ['Esta reserva es parte de una reserva grupal: se paga junto con las demás unidades', 409];
        }
        $problemaDeExtension = Extension::problemaParaPagar($reserva, $tipo);
        if ($problemaDeExtension !== null) {
            return $problemaDeExtension;
        }
        $problemaDeCambio = CambioDeFechas::problemaParaPagar($reserva, $tipo);
        if ($problemaDeCambio !== null) {
            return $problemaDeCambio;
        }
        $estado = VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']);
        if ($estado === 'expirada') {
            return ['Se venció el plazo para pagar la seña y las fechas se liberaron. Si siguen libres, podés volver a reservar', 409];
        }
        if ($estado === 'cancelada') {
            return ['Esa reserva está cancelada', 409];
        }
        if ($tipo === self::SENA) {
            return match ($estado) {
                'pendiente'                => null,
                'confirmada', 'finalizada' => ['La seña de esa reserva ya está pagada', 409],
                default                    => ['Esa reserva no se puede pagar', 409],
            };
        }
        return match (true) {
            $estado === 'pendiente'  => ['Primero tenés que pagar la seña', 409],
            $estado === 'finalizada' => ['Esa estadía ya terminó', 409],
            $estado !== 'confirmada' => ['Esa reserva no se puede pagar', 409],
            $reserva['monto_faltante'] === null || bccomp($reserva['monto_faltante'], '0', 2) <= 0
                                     => ['El saldo de esa reserva ya está pagado', 409],
            default                  => null,
        };
    }

    //Si ya pasó el día de cobro del saldo sin pagarlo (RF-26). Se cuenta en días de Argentina, como las fechas de la reserva.
    private function saldoVencido(?string $fechaCobro): bool
    {
        return $fechaCobro !== null && $fechaCobro < ValidadorFechas::hoy()->format('Y-m-d');
    }

    //El último día para pagar el saldo (decisión #75: la fecha de cobro, sin gracia): el mismo que anuncian los recordatorios y que usa la cancelación
    //automática (CobroDelSaldo::limiteDePago). null en las reservas viejas sin fecha_cobro.
    private function limiteDelSaldo(array $reserva): ?string
    {
        return $reserva['fecha_cobro'] === null ? null : CobroDelSaldo::limiteDePago($reserva['fecha_cobro'], $reserva['fecha_ingreso']);
    }

    //"Tenés tiempo hasta el 08/12/2026 inclusive: si no, la reserva se cancela sola."
    private function plazoDelSaldo(array $reserva): string
    {
        $limite = $this->limiteDelSaldo($reserva);
        if ($limite === null) {
            return 'Podés volver a intentarlo desde tus reservas.';
        }
        $dia = ValidadorFechas::fecha($limite)->format('d/m/Y');
        return "Tenés tiempo hasta el $dia inclusive: si no, la reserva se cancela sola.";
    }
}
