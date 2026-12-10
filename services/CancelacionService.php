<?php

namespace App\Services;

use App\Log\Evento;
use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use App\Log\Log;
use App\Mail\AvisoPagoMail;
use App\Models\Devolucion;
use App\Repository\PagoRepository;
use App\Repository\ReservaRepository;
use App\Validacion\CambioDeFechas;
use App\Validacion\EnvioTransaccion;
use App\Validacion\Estadia;
use App\Validacion\FirmadorPagos;
use App\Validacion\Firmadores;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\VerificadorBlockchain;

//Cancelar una reserva y devolverle al huésped lo que corresponde (L2-3, L2-18, decisiones #29, #35 y #63).
//La usan tres caminos, que tienen que hacer exactamente lo mismo con la plata:
//  - el huésped que cancela (ReservaService::cancelar): según la política;
//  - la cancelación automática del saldo vencido (decisión #23, scripts/cancelar-saldos-vencidos.php): según la política;
//  - el propietario que cancela (cancelarComoPropietario, decisión #63): se le devuelve TODO al huésped.
//Orden (decisión #35): se cancela y se anota la devolución 'pendiente' en una transacción de la base; se le avisa al
//propietario (L2-18); se manda devolver(...) al contrato; se anota el tx_hash; se le avisa al huésped.
//Si la red falla, la reserva queda cancelada igual y la devolución pendiente, sin tx_hash, para reintentarla.
//
//Las cuentas de cuánto se retiene y cuánto se devuelve están en el model Devolucion; el SQL, en los repositories.
//El firmador (el que manda devolver(...) al contrato) se pide recién cuando hace falta, así un test puede pasar otro.
class CancelacionService
{
    private const CAMBIO_A_MITAD = 'La reserva cambió mientras la cancelabas: actualizá la página';

    //$firmador: el que manda las devoluciones; por defecto, el configurado (real o simulado)
    public function __construct(private ?FirmadorPagos $firmador = null)
    {
    }

    //El firmador configurado, pedido la primera vez que se lo necesita
    private function firmador(): FirmadorPagos
    {
        return $this->firmador ??= Firmadores::configurado();
    }

    //Por qué no se puede cancelar esa reserva, como ErrorDeNegocio (para lanzarlo), o null si se puede (decisión #29).
    //Se cancela una pendiente sin vencer o una confirmada antes del día del ingreso. Vale para el huésped y el propietario.
    //Una extensión paga no se cancela (#70); una pendiente sí, y sus noches quedan libres. Un no-show ya está resuelto (#67).
    //$reserva necesita extiende_reserva_id (las consultas de cancelar lo traen).
    public static function problema(array $reserva): ?ErrorDeNegocio
    {
        $estado = VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']);
        $mensaje = match (true) {
            $estado === 'cancelada'  => 'Esa reserva ya estaba cancelada',
            $estado === 'expirada'   => 'Esa reserva ya venció sin pagar la seña: sus noches ya están libres',
            $estado === 'finalizada' => 'Esa estadía ya terminó',
            $estado === 'no_show'    => 'El huésped no se presentó: esa reserva ya está resuelta',
            $estado === 'confirmada' && ($reserva['extiende_reserva_id'] ?? null) !== null
                                     => 'Una extensión paga no se puede cancelar',
            //lo pagado al cambiar las fechas (RF-27) sigue a la reserva original: se cancela con ella
            ($reserva['cambio_de_reserva_id'] ?? null) !== null
                                     => 'Se cancela la reserva original',
            $estado === 'confirmada' && $reserva['fecha_ingreso'] <= ValidadorFechas::hoy()->format('Y-m-d')
                                     => 'La estadía ya empezó: no se puede cancelar desde la app',
            in_array($estado, ['pendiente', 'confirmada'], true) => null,
            default                  => 'Esa reserva no se puede cancelar',
        };
        return $mensaje === null ? null : new ErrorDeNegocio($mensaje, 409);
    }

    //Cuánto se retiene y cuánto se devuelve si se cancela hoy, con los pagos confirmados de la reserva.
    //$porElPropietario: si cancela el propietario se devuelve todo (Devolucion::total, #63); si no, según la política.
    public function devolucion(array $reserva, bool $porElPropietario = false): array
    {
        $pagos = PagoRepository::confirmadosDelHuesped((int) $reserva['id'], ['sena', 'saldo']);
        //las reservas anteriores al cobro no tienen fecha_cobro: se calcula como al reservar
        $reserva['fecha_cobro'] ??= Estadia::fechaCobro(ValidadorFechas::fecha($reserva['fecha_ingreso']))->format('Y-m-d');
        return $porElPropietario
            ? Devolucion::total($reserva, $pagos, ValidadorFechas::hoy())
            : Devolucion::calcular($reserva, $pagos, ValidadorFechas::hoy());
    }

    //Deja cancelada una reserva PENDIENTE (todavía no pagó nada: no hay devolución). UPDATE condicional: si se paga la
    //seña al mismo tiempo, o llegan dos pedidos juntos, solo cambia si sigue pendiente; si no, lanza 409.
    public function cancelarPendiente(int $reservaId, string $quien, ?string $motivo = null): void
    {
        $cambio = ReservaRepository::marcarCancelada($reservaId, $quien, $motivo, VencimientoReserva::ahora(), VencimientoReserva::pendienteVigente());
        if ($cambio === 0) {
            throw new ErrorDeNegocio(self::CAMBIO_A_MITAD, 409);
        }
        Evento::registrar('reserva.cancelada', ['reserva_id' => $reservaId], array_filter(['por' => $quien, 'motivo' => $motivo]));
    }

    //Cancela la reserva confirmada $reservaId y manda la devolución.
    //$sigueCancelable: recibe la reserva ya trabada y dice si todavía se puede cancelar (si otro pedido la cambió
    //mientras tanto, devuelve false y no se toca nada).
    //$limiteSaldo: la fecha límite del saldo (AAAA-MM-DD) si es la cancelación automática (la cancela la plataforma).
    //$motivoPropietario: el motivo, si la cancela el propietario: se le devuelve todo al huésped (#63).
    //Si no se pasa ninguno de los dos, la cancela el huésped.
    //Devuelve null si la reserva cambió, o ['reserva', 'devolucion', 'pago_id', 'envio', 'red'] ('red': el chain id
    //del firmador, para saber si la devolución es real o simulada).
    public function cancelarConDevolucion(int $reservaId, callable $sigueCancelable, ?string $limiteSaldo = null, ?string $motivoPropietario = null): ?array
    {
        $porElPropietario = $motivoPropietario !== null;
        $quien = $porElPropietario ? 'propietario' : ($limiteSaldo !== null ? 'plataforma' : 'huesped');
        $firmador = $this->firmador();

        $cancelada = Conexion::enTransaccion(function () use ($reservaId, $sigueCancelable, $porElPropietario, $quien, $motivoPropietario, $firmador, $limiteSaldo) {
            //Traba la reserva: si llegan dos cancelaciones juntas (o un pago del saldo), la segunda espera y ya la ve cancelada
            $reserva = ReservaRepository::paraCancelarConDevolucion($reservaId, true);
            if ($reserva === null || $reserva['estado'] !== 'confirmada' || !$sigueCancelable($reserva)) {
                return null;//no se cambió nada: cerrar la transacción vacía es lo mismo que volver atrás
            }
            $devolucion = $this->devolucion($reserva, $porElPropietario);
            ReservaRepository::marcarCancelada((int) $reserva['id'], $quien, $motivoPropietario, VencimientoReserva::ahora());
            //en la misma transacción: si la cancelación se vuelve atrás, el evento también
            Evento::registrar($quien === 'plataforma' ? 'reserva.cancelada_por_saldo_vencido' : 'reserva.cancelada',
                ['reserva_id' => (int) $reserva['id'], 'usuario_id' => (int) $reserva['huesped_id']],
                array_filter(['por' => $quien, 'motivo' => $motivoPropietario, 'limite_saldo' => $limiteSaldo,
                    'retencion' => $devolucion['retencion'], 'devolucion' => $devolucion['devolucion']], fn ($valor) => $valor !== null));
            $deCambios = $this->cancelarReservasDePago((int) $reserva['id'], $quien, $motivoPropietario, $porElPropietario, $firmador->red());

            $pagoId = null;
            if (bccomp($devolucion['devolucion_wei'], '0', 0) > 0 && bccomp($devolucion['devolucion'], '0', 2) > 0) {
                $pagoId = PagoRepository::anotarDevolucionPendiente((int) $reserva['id'], $devolucion, $firmador->red(), VencimientoReserva::ahora());
            }
            return [$reserva, $devolucion, $deCambios, $pagoId];
        });
        if ($cancelada === null) {
            return null;
        }
        [$reserva, $devolucion, $deCambios, $pagoId] = $cancelada;

        //L2-18: el propietario se entera antes de que salga la devolución (si canceló él, no hace falta avisarle)
        if (!$porElPropietario) {
            AvisoPagoMail::cancelacionAlPropietario(
                ['id' => $reserva['propietario_id'], 'nombre' => $reserva['propietario_nombre'], 'mail' => $reserva['propietario_mail']],
                $reserva['unidad_nombre'], $reserva['fecha_ingreso'], $reserva['fecha_egreso'], $devolucion['retencion'], $devolucion['devolucion'],
                $limiteSaldo !== null
            );
        }

        $envio = $pagoId === null ? null : $this->mandarDevolucion((int) $reserva['id'], $pagoId, $devolucion);
        $enCamino = $pagoId !== null && ($envio === null || !$envio->confirmada);
        //las devoluciones de las reservas de pago (solo si canceló el propietario): una por reserva del contrato.
        //Lo devuelto se suma al de la original, así el aviso y la respuesta dicen todo lo que se le devolvió.
        foreach ($deCambios as $deCambio) {
            $enviado = $this->mandarDevolucion($deCambio['reserva_id'], $deCambio['pago_id'], $deCambio['devolucion']);
            $devolucion['devolucion'] = bcadd($devolucion['devolucion'], $deCambio['devolucion']['devolucion'], 2);
            if ($pagoId === null) {//la original no devolvía nada: la respuesta muestra esta devolución
                $pagoId = $deCambio['pago_id'];
                $envio = $enviado;
            }
            $enCamino = $enCamino || $enviado === null || !$enviado->confirmada;
        }
        $huesped = ['id' => $reserva['huesped_id'], 'nombre' => $reserva['huesped_nombre'], 'mail' => $reserva['huesped_mail']];
        if ($porElPropietario) {
            AvisoPagoMail::cancelacionDelPropietario($huesped, $reserva['unidad_nombre'], $reserva['fecha_ingreso'], $reserva['fecha_egreso'], $motivoPropietario, $devolucion['devolucion'], $enCamino);
        } else {
            AvisoPagoMail::cancelacionAlHuesped($huesped, $reserva['unidad_nombre'], $devolucion['devolucion'], $devolucion['retencion'], $enCamino, $limiteSaldo);
        }

        return ['reserva' => $reserva, 'devolucion' => $devolucion, 'pago_id' => $pagoId, 'envio' => $envio, 'red' => $firmador->red()];
    }

    //El propietario cancela una reserva de su unidad, con un motivo (#63). Solo el propietario: el administrador no (#66).
    //  - pendiente: no se pagó nada, no hay devolución; se le avisa al huésped.
    //  - confirmada (antes del ingreso): se le devuelve al huésped todo lo que pagó.
    //La reserva de otro propietario "no existe" (404). Devuelve el cuerpo de la respuesta.
    public function cancelarComoPropietario(int $propietarioId, ?int $reservaId, string $motivo): array
    {
        $reserva = ($reservaId === null ? null : ReservaRepository::delPropietarioParaCancelar($reservaId, $propietarioId))
            ?? throw new ErrorDeNegocio('No encontramos esa reserva', 404);
        $problema = self::problema($reserva);
        if ($problema !== null) {
            throw $problema;
        }

        if (VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']) === 'pendiente') {
            $this->cancelarPendiente((int) $reserva['id'], 'propietario', $motivo);
            AvisoPagoMail::cancelacionDelPropietario(
                ['id' => $reserva['huesped_id'], 'nombre' => $reserva['huesped_nombre'], 'mail' => $reserva['huesped_mail']],
                $reserva['unidad_nombre'], $reserva['fecha_ingreso'], $reserva['fecha_egreso'], $motivo, '0.00', false
            );
            return ['ok' => 'Cancelaste la reserva: esas noches quedaron libres y le avisamos al huésped'];
        }

        //Al trabar la reserva se vuelve a mirar que siga siendo de una unidad suya y cancelable
        $resultado = $this->cancelarConDevolucion((int) $reserva['id'], fn (array $trabada) =>
            (int) $trabada['propietario_id'] === $propietarioId && self::problema($trabada) === null, null, $motivo);
        if ($resultado === null) {
            throw new ErrorDeNegocio(self::CAMBIO_A_MITAD, 409);
        }
        ['devolucion' => $devolucion, 'pago_id' => $pagoId, 'envio' => $envio, 'red' => $red] = $resultado;
        $monto = '$' . number_format((float) $devolucion['devolucion'], 2, ',', '.');
        return [
            'ok'         => "Cancelaste la reserva: esas noches quedaron libres y le devolvemos $monto al huésped (todo lo que pagó)",
            'devolucion' => [
                'pagado'     => ['sena' => $devolucion['pagado_sena'], 'saldo' => $devolucion['pagado_saldo']],
                'devolucion' => $devolucion['devolucion'],
                'estado'     => $pagoId === null ? null : ($envio !== null && $envio->confirmada ? 'confirmado' : 'pendiente'),
                'tx_hash'    => $envio?->txHash,
                'red'        => $pagoId === null ? null : $red,
                'simulado'   => $pagoId === null ? null : $red !== VerificadorBlockchain::RED_BASE_SEPOLIA,
            ],
        ];
    }

    //Cancela las reservas de pago de los cambios de fecha de una original que se cancela (RF-27), con la original ya
    //trabada. La que esperaba el pago se cancela y libera sus noches. La pagada se cancela con la original: si canceló el
    //propietario se le devuelve todo (#63) y se anota la devolución pendiente; si no, lo pagado queda retenido como el
    //resto de la reserva (con el saldo ya cubierto, #62) y se liquida igual (Liquidacion).
    //Devuelve las devoluciones a mandar: [['reserva_id', 'pago_id', 'devolucion'], ...].
    private function cancelarReservasDePago(int $originalId, string $quien, ?string $motivo, bool $porElPropietario, int $red): array
    {
        $devoluciones = [];
        foreach (CambioDeFechas::reservasDePago($originalId, true) as $deCambio) {
            $id = (int) $deCambio['id'];
            if ($deCambio['estado'] !== 'confirmada') {
                ReservaRepository::marcarCancelada($id, $quien, $motivo, VencimientoReserva::ahora(), VencimientoReserva::pendienteVigente());
                continue;
            }
            ReservaRepository::marcarCancelada($id, $quien, $motivo, VencimientoReserva::ahora());
            if (!$porElPropietario) {
                continue;
            }
            $pagos = PagoRepository::confirmadosDelHuesped($id, ['sena']);
            $devolucion = Devolucion::total(['fecha_cobro' => ValidadorFechas::hoy()->format('Y-m-d')], $pagos, ValidadorFechas::hoy());
            if (bccomp($devolucion['devolucion_wei'], '0', 0) <= 0) {
                continue;
            }
            $pagoId = PagoRepository::anotarDevolucionPendiente($id, $devolucion, $red, VencimientoReserva::ahora());
            $devoluciones[] = ['reserva_id' => $id, 'pago_id' => $pagoId, 'devolucion' => $devolucion];
        }
        return $devoluciones;
    }

    //Manda al contrato una devolución ya anotada como pendiente y anota el tx_hash. Si la red falla, queda pendiente para
    //reintentarla (scripts/reintentar-devoluciones.php) y devuelve null.
    private function mandarDevolucion(int $reservaId, int $pagoId, array $devolucion): ?EnvioTransaccion
    {
        $envio = null;
        try {
            $envio = $this->firmador()->devolver($reservaId, $devolucion['billetera'], $devolucion['devolucion_wei']);
            PagoRepository::anotarEnvio($pagoId, $envio->txHash, $envio->confirmada, VencimientoReserva::ahora());
            Evento::registrar($envio->confirmada ? 'devolucion.confirmada' : 'devolucion.enviada', ['reserva_id' => $reservaId],
                ['monto_pesos' => $devolucion['devolucion'], 'tx_hash' => strtolower($envio->txHash)]);
            return $envio;
        } catch (\Throwable $e) {
            //la reserva ya está cancelada: la devolución queda pendiente, sin tx_hash, para reintentarla
            Log::error('No se pudo mandar la devolución', $e, ['reserva_id' => $reservaId, 'pago_id' => $pagoId, 'tx_hash' => $envio?->txHash]);
            Evento::registrar('devolucion.demorada', ['reserva_id' => $reservaId], ['monto_pesos' => $devolucion['devolucion']]);
            return null;
        }
    }
}
