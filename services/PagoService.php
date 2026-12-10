<?php

namespace App\Services;

use App\Log\Evento;
use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use App\Mail\AvisoPagoMail;
use App\Mail\ReservaNuevaMail;
use App\Models\Reserva;
use App\Repository\PagoRepository;
use App\Repository\ReservaRepository;
use App\Validacion\CambioDeFechas;
use App\Validacion\Extension;
use App\Validacion\ResultadoVerificacion;
use App\Validacion\TipoDeCambio;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\VerificadorPagos;
use App\Validacion\Verificadores;

//Los pagos de una reserva: la seña (L2-28) y el saldo (L2-6), con el aviso si fallan (L2-30, RF-26).
//El huésped paga desde su billetera llamando a pagarSena(reservaId) o pagarSaldo(reservaId) del contrato (el ETH queda
//retenido ahí) y el front le pasa al back el hash de la transacción. Este service la verifica (VerificadorPagos) y la
//guarda en pagos:
//  - la seña confirma la reserva. Se paga solo mientras la reserva pendiente guarda sus noches (bloqueo_expira_en).
//  - el saldo (reservas.monto_faltante) se paga con la reserva confirmada, hasta su fecha de cobro. Al pagarlo,
//    monto_faltante queda en 0.
//Los montos se cobran en wei: los pesos pasados con el tipo de cambio fijo pesos_por_eth (TipoDeCambio).
//Una extensión de la estadía (decisión #70) se paga igual que una seña, entera y sin saldo, mientras la estadía sigue
//en curso. La reserva de pago de un cambio de fechas (RF-27) también, y al confirmarse se aplica el cambio en la
//original (CambioDeFechas::aplicarPagado, en la misma transacción).
//
//Lo usa PagosController. Si una regla no deja pagar, lanza ErrorDeNegocio y la responde el Router.
class PagoService
{
    private const NOMBRES = [Reserva::SENA => 'de la seña', Reserva::SALDO => 'del saldo'];//"el pago de la seña"

    //El verificador de pagos entra por acá (los tests pueden pasar uno); si no viene, se usa el configurado
    //(simulado o blockchain), recién cuando hace falta: un pedido que se rechaza antes no lo necesita.
    public function __construct(private ?VerificadorPagos $verificador = null)
    {
    }

    //El verificador que se usa: el que se pasó, o el configurado
    private function verificador(): VerificadorPagos
    {
        return $this->verificador ??= Verificadores::configurado();
    }

    //Lo que necesita el front para pagar la seña o el saldo de una reserva del huésped: el monto en pesos y en wei,
    //hasta cuándo se puede pagar y los datos para armar la transacción.
    public function datosParaPagar(int $huespedId, ?int $reservaId, string $tipo): array
    {
        $reserva = ($reservaId === null ? null : ReservaRepository::delHuesped($reservaId, $huespedId))
            ?? throw new ErrorDeNegocio('No encontramos esa reserva', 404);
        $problema = $this->problemaParaPagar($reserva, $tipo);
        if ($problema !== null) {
            throw $problema;
        }
        //Sin días de gracia (#75): pasado el último día ya no se arma un pago nuevo del saldo; la reserva se cancela sola.
        //Solo acá, al pedir los datos: si firmó la transacción antes y se confirma después, se registra igual.
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        $limite = $tipo === Reserva::SALDO ? $reserva->limiteDelSaldo() : null;
        if ($limite !== null && $limite < $hoy) {
            throw new ErrorDeNegocio('Se venció el plazo para pagar el saldo (era hasta el '
                . ValidadorFechas::fecha($limite)->format('d/m/Y') . '): la reserva se cancela sola', 409);
        }

        $montoPesos = $reserva->monto($tipo);
        $pesosPorEth = TipoDeCambio::pesosPorEth();
        $montoWei = TipoDeCambio::aWei($montoPesos, $pesosPorEth);

        $plazo = $tipo === Reserva::SENA
            ? ['vence_en' => $reserva->venceEnIso(VencimientoReserva::ahora())]
            : ['fecha_cobro' => $reserva->fechaCobro, 'vencido' => $reserva->saldoVencido($hoy),
               'limite_pago' => $reserva->limiteDelSaldo()];//el último día para pagarlo (decisión #23)

        return [
            'reserva_id'    => $reserva->id,
            'tipo'          => $tipo,
            'monto_pesos'   => $montoPesos,
            'monto_wei'     => $montoWei,//texto: no entra en un número de JavaScript sin perder precisión
            'pesos_por_eth' => $pesosPorEth,
            'red'           => $this->verificador()->red(),//chain id
        ] + $plazo + [
            'pago'          => $this->verificador()->datosParaPagar($reserva->id, $tipo, $montoWei),
        ];
    }

    //Verifica la transacción de un pago y, según cómo terminó, la guarda, avisa por mail y devuelve qué responder.
    //$huesped: el usuario logueado (para los mails) · $tipoPedido: sena, saldo o null (pendiente → seña, si no saldo).
    public function confirmar(array $huesped, ?int $reservaId, string $txHash, ?string $tipoPedido): ResultadoDelPago
    {
        if ($reservaId === null) {
            throw new ErrorDeNegocio('No encontramos esa reserva', 404);
        }
        $pago = $this->registrarPago((int) $huesped['id'], $reservaId, $txHash, $tipoPedido);
        if ($pago === null) {
            return ResultadoDelPago::pendiente();
        }
        return $pago['confirmado'] ? $this->confirmado($huesped, $pago) : $this->fallido($huesped, $pago);
    }

    //Verifica la transacción y guarda el pago, todo en una transacción de base.
    //Devuelve lo que necesitan el aviso y la respuesta, o null si la transacción todavía no está en un bloque.
    private function registrarPago(int $huespedId, int $reservaId, string $txHash, ?string $tipoPedido): ?array
    {
        try {
            $pago = Conexion::enTransaccion(function () use ($huespedId, $reservaId, $txHash, $tipoPedido) {
                //Traba la reserva hasta el commit: si llegan dos confirmaciones juntas, la segunda espera y ve la
                //reserva ya pagada (así nunca hay dos pagos confirmados de lo mismo). Mientras tanto se consulta la
                //red: con el verificador real conviene que tarde poco, con un timeout.
                //Si es una extensión o un cambio de fechas, primero se traba su reserva original, en el mismo orden
                //que el egreso.
                Extension::trabarOriginal($huespedId, $reservaId);
                CambioDeFechas::trabarOriginal($huespedId, $reservaId);
                $reserva = ReservaRepository::delHuesped($reservaId, $huespedId, true)
                    ?? throw new ErrorDeNegocio('No encontramos esa reserva', 404);
                $tipo = $tipoPedido ?? $reserva->tipoDePagoQueSigue();

                $problema = $this->problemaParaPagar($reserva, $tipo);
                if ($problema !== null) {
                    //si se le venció el plazo de la seña, queda 'expirada' (se guarda: no se lanza acá adentro,
                    //porque enTransaccion volvería todo atrás) y después se responde el problema
                    if ($reserva->vencida(VencimientoReserva::ahora())) {
                        ReservaRepository::marcarExpirada($reserva->id);
                    }
                    return $problema;
                }
                $this->asegurarTxHashLibre($txHash, $reserva->id);

                $montoPesos = $reserva->monto($tipo);
                $pesosPorEth = TipoDeCambio::pesosPorEth();
                $montoWei = TipoDeCambio::aWei($montoPesos, $pesosPorEth);
                $resultado = $this->verificador()->verificar($txHash, $reserva->id, $tipo, $montoWei);
                if ($resultado->estado === ResultadoVerificacion::PENDIENTE) {
                    return null;//no se guardó nada
                }

                $confirmado = $resultado->estado === ResultadoVerificacion::CONFIRMADO;
                //se guarda lo que entró de verdad al contrato (puede ser un poco más que lo pedido): las devoluciones
                //se calculan sobre eso (decisión #32)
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
                    'red'           => $this->verificador()->red(),
                ];
                $pago['cambio_aplicado'] = $this->anotarPago($pago);
                return $pago;
            });
        } catch (\PDOException $e) {
            //23000: otra petición guardó la misma transacción al mismo tiempo (tx_hash y billetera son únicos)
            if ($e->getCode() === '23000') {
                throw new ErrorDeNegocio('Esa transacción ya se usó para otro pago', 409, [], $e);
            }
            throw $e;
        }

        if ($pago instanceof ErrorDeNegocio) {
            throw $pago;//no se podía pagar: se lanza recién ahora, con la transacción ya cerrada
        }
        return $pago;
    }

    //Por qué no se puede pagar la seña o el saldo de esa reserva, o null si se puede. El orden importa: primero
    //si es de un grupo, después las reglas de las extensiones y de los cambios de fechas, y al final el estado.
    private function problemaParaPagar(Reserva $reserva, string $tipo): ?ErrorDeNegocio
    {
        $problema = $reserva->problemaDeGrupo();
        if ($problema !== null) {
            return $problema;
        }
        foreach ([Extension::problemaParaPagar($reserva->comoFila(), $tipo), CambioDeFechas::problemaParaPagar($reserva->comoFila(), $tipo)] as $otro) {
            if ($otro !== null) {
                return new ErrorDeNegocio(...$otro);//[mensaje, código HTTP]
            }
        }
        return $reserva->problemaParaPagar($tipo, VencimientoReserva::ahora());
    }

    //Una transacción paga una sola cosa (la base solo lo asegura por billetera: acá, para cualquiera)
    private function asegurarTxHashLibre(string $txHash, int $reservaId): void
    {
        $usado = PagoRepository::porTxHash($txHash);
        if ($usado === null) {
            return;
        }
        throw new ErrorDeNegocio(
            $usado['estado'] === 'fallido' && (int) $usado['reserva_id'] === $reservaId
                ? 'Esa transacción ya falló: tenés que pagar de nuevo'
                : 'Esa transacción ya se usó para otro pago',
            409
        );
    }

    //Anota el pago y, si se confirmó, deja la reserva como corresponde: la seña la confirma (y si era la reserva de
    //pago de un cambio de fechas, aplica el cambio en la original) y el saldo la deja sin nada que pagar.
    //Devuelve el id del cambio de fechas aplicado, o null si no había ninguno.
    private function anotarPago(array $pago): ?int
    {
        //un intento fallido se guarda si se sabe quién lo pagó (pagos.billetera es obligatoria);
        //una transacción que ni existe no deja rastro, solo el aviso
        if ($pago['billetera'] !== null) {
            $ahora = VencimientoReserva::ahora();
            PagoRepository::anotar(
                $pago['reserva']->id, $pago['tipo'], $pago['monto_pesos'], $pago['monto_wei'], $pago['pesos_por_eth'],
                strtolower($pago['billetera']), $pago['red'], $pago['tx_hash'], $pago['estado'],
                $ahora, $pago['confirmado'] ? $ahora : null,
            );
        }
        $reservaId = $pago['reserva']->id;
        $detalle = ['tipo' => $pago['tipo'], 'monto_pesos' => $pago['monto_pesos'], 'tx_hash' => $pago['tx_hash'], 'red' => $pago['red']];
        if (!$pago['confirmado']) {
            Evento::registrar('reserva.pago_fallido', ['reserva_id' => $reservaId], $detalle + ['motivo' => $pago['motivo']]);
            return null;
        }
        if ($pago['tipo'] === Reserva::SENA) {
            ReservaRepository::confirmar($reservaId);
            $cambioId = CambioDeFechas::aplicarPagado($reservaId);//si es un cambio de fechas, el evento lo anota CambioDeFechas
            $extiende = $pago['reserva']->extiendeReservaId;
            if ($cambioId === null && $extiende !== null) {//la extensión se anota en la reserva que extiende
                Evento::registrar('reserva.extension_pagada', ['reserva_id' => $extiende], $detalle + ['extension_id' => $reservaId]);
            } elseif ($cambioId === null) {
                Evento::registrar('reserva.sena_pagada', ['reserva_id' => $reservaId], $detalle);
            }
            return $cambioId;
        }
        ReservaRepository::limpiarSaldo($reservaId);
        Evento::registrar('reserva.saldo_pagado', ['reserva_id' => $reservaId], $detalle);
        return null;
    }

    //El pago entró: le avisa por mail al huésped (y al propietario, si es un cambio de fechas, una extensión o una
    //reserva nueva) y devuelve el 200.
    private function confirmado(array $huesped, array $pago): ResultadoDelPago
    {
        /** @var Reserva $reserva */
        $reserva = $pago['reserva'];
        $unidad = $reserva->unidadNombre;

        if ($pago['cambio_aplicado'] !== null) {
            CambioDeFechas::avisarAplicado($pago['cambio_aplicado']);//al huésped y al propietario
            $ok = "Pagaste el cambio de fechas: tu estadía en $unidad es del " . ValidadorFechas::fecha($reserva->fechaIngreso)->format('d/m/Y')
                . ' al ' . ValidadorFechas::fecha($reserva->fechaEgreso)->format('d/m/Y');
        } elseif ($reserva->extiendeReservaId !== null) {
            Extension::avisarConfirmada($reserva->id);//al huésped y al propietario
            $ok = "Pagaste la extensión: tu estadía en $unidad sigue hasta el " . ValidadorFechas::fecha($reserva->fechaEgreso)->format('d/m/Y');
        } elseif ($pago['tipo'] === Reserva::SENA) {
            $pagoTotal = $reserva->pagoTotal();
            //decisiones #23 y #75: desde la seña se le avisa hasta cuándo puede pagar el saldo y qué pasa si no lo paga
            AvisoPagoMail::senaConfirmada($huesped, $unidad, $reserva->fechaIngreso, $reserva->fechaEgreso, $pago['monto_pesos'],
                $reserva->saldoDelAviso(), $pagoTotal, $reserva->horarios());
            ReservaNuevaMail::avisar([$reserva->id]);//al propietario y a su administrador: entró una reserva
            $ok = $pagoTotal
                ? "Pagaste el total: tu reserva en $unidad está confirmada y paga"
                : "Pagaste la seña: tu reserva en $unidad está confirmada";
        } else {
            AvisoPagoMail::saldoConfirmado($huesped, $unidad, $reserva->fechaIngreso, $pago['monto_pesos'], $reserva->horarios());
            $ok = "Pagaste el saldo: tu reserva en $unidad está paga";
        }

        return ResultadoDelPago::confirmado([
            'ok'      => $ok,
            'tipo'    => $pago['tipo'],
            'reserva' => ['id' => $reserva->id, 'estado' => 'confirmada'],
            'pago'    => ['monto_pesos' => $pago['monto_pesos'], 'monto_wei' => $pago['monto_wei'], 'tx_hash' => $pago['tx_hash'], 'red' => $pago['red']],
        ]);
    }

    //El pago falló (L2-30 / RF-26): le avisa por mail al huésped y devuelve el 402 con el motivo y hasta cuándo puede
    //volver a pagar. El motivo no se guarda: pagos no tiene dónde, va en la respuesta y en el mail.
    private function fallido(array $huesped, array $pago): ResultadoDelPago
    {
        /** @var Reserva $reserva */
        $reserva = $pago['reserva'];
        $unidad = $reserva->unidadNombre;
        $motivo = $pago['motivo'];

        if ($pago['tipo'] === Reserva::SENA) {
            AvisoPagoMail::senaFallida($huesped, $unidad, $motivo, $reserva->bloqueoExpiraEn);
            $plazo = $reserva->bloqueoExpiraEn === null
                ? ''
                : ' Podés pagar de nuevo hasta las ' . VencimientoReserva::horaArgentina($reserva->bloqueoExpiraEn);
            $extra = ['vence_en' => $reserva->venceEnIso(VencimientoReserva::ahora())];
        } else {
            AvisoPagoMail::saldoFallido($huesped, $unidad, $motivo, $reserva->limiteDelSaldo());
            $plazo = ' ' . $this->plazoDelSaldo($reserva);
            $extra = ['fecha_cobro' => $reserva->fechaCobro, 'limite_pago' => $reserva->limiteDelSaldo()];
        }

        return ResultadoDelPago::fallido([
            'error'  => 'No pudimos confirmar el pago ' . self::NOMBRES[$pago['tipo']] . ": {$motivo}.{$plazo}",
            'tipo'   => $pago['tipo'],
            'motivo' => $motivo,
        ] + $extra);
    }

    //"Tenés tiempo hasta el 08/12/2026 inclusive: si no, la reserva se cancela sola."
    private function plazoDelSaldo(Reserva $reserva): string
    {
        $limite = $reserva->limiteDelSaldo();
        if ($limite === null) {
            return 'Podés volver a intentarlo desde tus reservas.';
        }
        $dia = ValidadorFechas::fecha($limite)->format('d/m/Y');
        return "Tenés tiempo hasta el $dia inclusive: si no, la reserva se cancela sola.";
    }
}
