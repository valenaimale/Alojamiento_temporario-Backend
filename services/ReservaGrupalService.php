<?php

namespace App\Services;

use App\Log\Evento;
use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use App\Mail\AvisoPagoMail;
use App\Mail\ReservaNuevaMail;
use App\Repository\PagoRepository;
use App\Repository\ReservaRepository;
use App\Validacion\CobroDelSaldo;
use App\Validacion\ReservaGrupal;
use App\Validacion\ResultadoVerificacion;
use App\Validacion\TipoDeCambio;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\VerificadorPagos;
use App\Validacion\Verificadores;

//La reserva grupal del huésped (US4.4): reservar varias unidades de una grupal y pagarlas juntas.
//Las reglas están en validacion/ReservaGrupal.php y en docs/api/reserva-grupal.md.
//Cada unidad es una reserva común: se cancela por separado con POST /reservas/cancelar, y se liquida sola.
//El pago es UNA transacción del contrato para todo el grupo (pagarSenaGrupal o pagarSaldoGrupal), que emite un
//PagoRealizado por reserva: se verifica reserva por reserva con el mismo verificador de un pago común.
//
//Lo usa ReservasGrupalesController. Si una regla no deja seguir, lanza ErrorDeNegocio y la responde el Router.
class ReservaGrupalService
{
    private const NOMBRES = [ReservaGrupal::SENA => 'de la seña', ReservaGrupal::SALDO => 'del saldo'];

    //El verificador de pagos entra por acá (los tests pueden pasar uno); si no viene, se usa el configurado,
    //recién cuando hace falta: un pedido que se rechaza antes no lo necesita.
    public function __construct(private ?VerificadorPagos $verificador = null)
    {
    }

    //Reserva las unidades elegidas de la grupal: un grupo con una reserva pendiente por unidad, con los 10 minutos
    //para pagar la seña de todas juntas. $fechas: ['ingreso', 'egreso'] ya validadas. Devuelve el cuerpo (201).
    public function crear(int $huespedId, int $grupalId, array $fechas, int $personas, array $unidadIds): array
    {
        $resultado = ReservaGrupal::crear($huespedId, $grupalId, $fechas, $personas, $unidadIds);
        if (isset($resultado['error'])) {
            throw new ErrorDeNegocio(...$resultado['error']);//[mensaje, código HTTP]
        }

        $sena = array_reduce($resultado['reservas'], fn ($suma, $r) => bcadd($suma, $r['sena'], 2), '0.00');
        $total = array_reduce($resultado['reservas'], fn ($suma, $r) => bcadd($suma, $r['precio_total'], 2), '0.00');
        return [
            'ok'    => 'Reservaste ' . count($resultado['reservas']) . ' unidades: pagá la seña antes de las '
                . VencimientoReserva::horaArgentina($resultado['expira_en']) . ' para confirmarlas',
            'grupo' => [
                'id'            => $resultado['grupo_id'],
                'ingreso'       => $fechas['ingreso']->format('Y-m-d'),
                'egreso'        => $fechas['egreso']->format('Y-m-d'),
                'personas'      => $personas,
                'importe_total' => $total,
                'importe_sena'  => $sena,
                'vence_en'      => VencimientoReserva::venceEnIso('pendiente', $resultado['expira_en']),
                'reservas'      => $resultado['reservas'],
            ],
        ];
    }

    //Lo que necesita el front para pagar la seña o el saldo del grupo: cuánto es (en pesos y en wei, en total y por
    //reserva), hasta cuándo se puede pagar y los datos para llamar a pagarSenaGrupal o pagarSaldoGrupal(ids, montos).
    public function datosParaPagar(int $huespedId, ?int $grupoId, string $tipo): array
    {
        $reservas = $grupoId === null ? [] : ReservaGrupal::reservas($grupoId, $huespedId);
        $aPagar = ReservaGrupal::aPagar($tipo, $reservas);
        $problema = ReservaGrupal::problemaParaPagar($tipo, $reservas, $aPagar);
        if ($problema !== null) {
            throw new ErrorDeNegocio(...$problema);
        }
        //Sin días de gracia (#75): pasado el último día no se arma un pago nuevo del saldo del grupo (se cancelan todas).
        $limite = $tipo === ReservaGrupal::SALDO ? self::limite($aPagar) : null;
        if ($limite !== null && $limite < ValidadorFechas::hoy()->format('Y-m-d')) {
            throw new ErrorDeNegocio('Se venció el plazo para pagar el saldo del grupo (era hasta el '
                . ValidadorFechas::fecha($limite)->format('d/m/Y') . '): las reservas se cancelan solas', 409);
        }

        $pesosPorEth = TipoDeCambio::pesosPorEth();
        $detalle = [];
        $totalPesos = '0.00';
        $totalWei = '0';
        foreach ($aPagar as $reserva) {
            $montoWei = TipoDeCambio::aWei($reserva['monto'], $pesosPorEth);
            $detalle[] = ['reserva_id' => (int) $reserva['id'], 'unidad' => $reserva['unidad_nombre'],
                          'monto_pesos' => $reserva['monto'], 'monto_wei' => $montoWei];
            $totalPesos = bcadd($totalPesos, $reserva['monto'], 2);
            $totalWei = bcadd($totalWei, $montoWei, 0);//la suma de los montos de cada reserva: lo que exige el contrato
        }

        $plazo = $tipo === ReservaGrupal::SENA
            ? ['vence_en' => VencimientoReserva::venceEnIso('pendiente', $aPagar[0]['bloqueo_expira_en'])]
            : ['fecha_cobro' => ReservaGrupal::fechaCobro($aPagar), 'limite_pago' => self::limite($aPagar)];
        $pago = $this->verificador()->datosParaPagar((int) $aPagar[0]['id'], $tipo, $totalWei);
        $pago['funcion'] = $tipo === ReservaGrupal::SALDO ? 'pagarSaldoGrupal' : 'pagarSenaGrupal';

        return [
            'grupo_id'      => $grupoId,
            'tipo'          => $tipo,
            'monto_pesos'   => $totalPesos,
            'monto_wei'     => $totalWei,//texto: no entra en un número de JavaScript sin perder precisión
            'pesos_por_eth' => $pesosPorEth,
            'red'           => $this->verificador()->red(),
        ] + $plazo + [
            'reservas'      => $detalle,//en este orden van los ids y los montos de la llamada al contrato
            'pago'          => $pago,
        ];
    }

    //Verifica la transacción del pago grupal reserva por reserva. Como el contrato es todo o nada, o se confirman
    //todas o ninguna:
    //  - confirmada: guarda un pago por reserva (todos con el mismo tx_hash); la seña confirma las reservas y el saldo
    //    las deja sin nada que pagar (200);
    //  - todavía no está en un bloque: no guarda nada, el front vuelve a preguntar (202);
    //  - fallida: guarda el intento de cada reserva, le avisa al huésped por mail y devuelve por qué (402).
    //$huesped: el usuario logueado (para los mails).
    public function confirmar(array $huesped, ?int $grupoId, string $txHash, string $tipo): ResultadoDelPago
    {
        $huespedId = (int) $huesped['id'];
        $pago = $this->registrarPago($huespedId, $grupoId, $txHash, $tipo);
        if ($pago === null) {
            return ResultadoDelPago::pendiente();
        }

        ['a_pagar' => $aPagar, 'confirmado' => $confirmado, 'motivo' => $motivo] = $pago;
        $nombres = ReservaGrupal::nombres($aPagar);
        $total = array_reduce($aPagar, fn ($suma, $r) => bcadd($suma, $r['monto'], 2), '0.00');
        $primera = $aPagar[0];
        if ($confirmado) {
            if ($tipo === ReservaGrupal::SENA) {
                $saldo = self::saldoDelGrupo($grupoId, $huespedId);
                //sin saldo después de la seña: reservó con 5 días o menos y pagó el total de todas las unidades (#75)
                AvisoPagoMail::senaConfirmada($huesped, $nombres, $primera['fecha_ingreso'], $primera['fecha_egreso'], $total, $saldo, $saldo === null);
                //un mail por propietario (las unidades pueden ser de dueños distintos) y uno para el administrador
                ReservaNuevaMail::avisar(array_map('intval', array_column($aPagar, 'id')));
                $ok = $saldo === null
                    ? "Pagaste el total: tu reserva grupal ($nombres) está confirmada y paga"
                    : "Pagaste la seña: tu reserva grupal ($nombres) está confirmada";
            } else {
                AvisoPagoMail::saldoConfirmado($huesped, $nombres, $primera['fecha_ingreso'], $total);
                $ok = "Pagaste el saldo: tu reserva grupal ($nombres) está paga";
            }
            return ResultadoDelPago::confirmado([
                'ok'       => $ok,
                'tipo'     => $tipo,
                'grupo_id' => $grupoId,
                'pago'     => ['monto_pesos' => $total, 'tx_hash' => $txHash, 'red' => $this->verificador()->red(),
                               'reservas' => array_map(fn ($r) => (int) $r['id'], $aPagar)],
            ]);
        }

        if ($tipo === ReservaGrupal::SENA) {
            AvisoPagoMail::senaFallida($huesped, $nombres, $motivo, $primera['bloqueo_expira_en']);
        } else {
            AvisoPagoMail::saldoFallido($huesped, $nombres, $motivo, self::limite($aPagar));
        }
        return ResultadoDelPago::fallido([
            'error'  => 'No pudimos confirmar el pago ' . self::NOMBRES[$tipo] . " de la reserva grupal: $motivo. Podés volver a intentarlo",
            'tipo'   => $tipo,
            'motivo' => $motivo,
        ]);
    }

    //Verifica la transacción y guarda los pagos del grupo, todo en una transacción de base.
    //Devuelve ['a_pagar', 'confirmado', 'motivo'], o null si la transacción todavía no está en un bloque.
    private function registrarPago(int $huespedId, ?int $grupoId, string $txHash, string $tipo): ?array
    {
        try {
            $pago = Conexion::enTransaccion(function () use ($huespedId, $grupoId, $txHash, $tipo) {
                //Traba las reservas del grupo hasta el commit: si llegan dos confirmaciones juntas, la segunda espera y
                //las ve ya pagadas (nunca hay dos pagos confirmados de lo mismo)
                $reservas = $grupoId === null ? [] : ReservaGrupal::reservas($grupoId, $huespedId, true);
                $aPagar = ReservaGrupal::aPagar($tipo, $reservas);
                $problema = ReservaGrupal::problemaParaPagar($tipo, $reservas, $aPagar);
                if ($problema !== null) {
                    //si la seña venció, la base queda en 'expirada' (como en un pago común). Se guarda: el problema no
                    //se lanza acá adentro, porque enTransaccion volvería todo atrás; se lanza después.
                    foreach ($reservas as $reserva) {
                        if (VencimientoReserva::vencida($reserva['estado'], $reserva['bloqueo_expira_en'])) {
                            ReservaRepository::marcarExpirada((int) $reserva['id']);
                        }
                    }
                    return new ErrorDeNegocio(...$problema);
                }

                //una transacción paga una sola cosa: no puede haberse usado para otro pago
                if (PagoRepository::porTxHash($txHash) !== null) {
                    throw new ErrorDeNegocio('Esa transacción ya se usó para otro pago', 409);
                }

                $pesosPorEth = TipoDeCambio::pesosPorEth();
                $resultados = [];
                foreach ($aPagar as $reserva) {
                    $montoWei = TipoDeCambio::aWei($reserva['monto'], $pesosPorEth);
                    $resultados[] = [$reserva, $montoWei, $this->verificador()->verificar($txHash, (int) $reserva['id'], $tipo, $montoWei)];
                }
                $estados = array_map(fn ($r) => $r[2]->estado, $resultados);
                if (in_array(ResultadoVerificacion::PENDIENTE, $estados, true)) {
                    return null;//no se guardó nada
                }

                //todo o nada, como el contrato: si una reserva no se confirmó, el pago del grupo falló entero
                $confirmado = !in_array(ResultadoVerificacion::FALLIDO, $estados, true);
                $motivo = null;
                $ahora = VencimientoReserva::ahora();
                foreach ($resultados as [$reserva, $montoWei, $resultado]) {
                    $motivo ??= $resultado->estado === ResultadoVerificacion::FALLIDO ? $resultado->motivo : null;
                    if ($resultado->billetera === null) {
                        continue;//una transacción que ni existe no deja rastro, solo el aviso
                    }
                    //lo que entró de verdad al contrato (puede ser un poco más que lo pedido): de ahí salen las devoluciones (#32)
                    $wei = $confirmado && $resultado->montoWei !== null ? $resultado->montoWei : $montoWei;
                    PagoRepository::anotar(
                        (int) $reserva['id'], $tipo, $reserva['monto'], $wei, $pesosPorEth, strtolower($resultado->billetera),
                        $this->verificador()->red(), $txHash, $confirmado ? ResultadoVerificacion::CONFIRMADO : ResultadoVerificacion::FALLIDO,
                        $ahora, $confirmado ? $ahora : null,
                    );
                    if ($confirmado) {
                        if ($tipo === ReservaGrupal::SENA) {
                            ReservaRepository::confirmar((int) $reserva['id']);
                        } else {
                            ReservaRepository::limpiarSaldo((int) $reserva['id']);
                        }
                    }
                    $tipoEvento = !$confirmado ? 'reserva.pago_fallido' : ($tipo === ReservaGrupal::SENA ? 'reserva.sena_pagada' : 'reserva.saldo_pagado');
                    Evento::registrar($tipoEvento, ['reserva_id' => (int) $reserva['id']], [
                        'tipo' => $tipo, 'monto_pesos' => $reserva['monto'], 'tx_hash' => $txHash, 'grupo_id' => $grupoId,
                    ] + ($confirmado ? [] : ['motivo' => $resultado->motivo]));
                }
                return ['a_pagar' => $aPagar, 'confirmado' => $confirmado, 'motivo' => $motivo];
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {//otra petición guardó la misma transacción al mismo tiempo
                throw new ErrorDeNegocio('Esa transacción ya se usó para otro pago', 409, [], $e);
            }
            throw $e;
        }

        if ($pago instanceof ErrorDeNegocio) {
            throw $pago;//no se podía pagar: se lanza recién ahora, con la transacción ya cerrada
        }
        return $pago;
    }

    //El verificador que se usa: el que se pasó, o el configurado (simulado o blockchain)
    private function verificador(): VerificadorPagos
    {
        return $this->verificador ??= Verificadores::configurado();
    }

    //Lo que queda de saldo del grupo después de la seña, para el mail (#23), o null si no queda nada
    private static function saldoDelGrupo(int $grupoId, int $huespedId): ?array
    {
        $saldos = ReservaGrupal::aPagar(ReservaGrupal::SALDO, ReservaGrupal::reservas($grupoId, $huespedId));
        if ($saldos === []) {
            return null;
        }
        return [
            'monto'       => array_reduce($saldos, fn ($suma, $r) => bcadd($suma, $r['monto'], 2), '0.00'),
            'fecha_cobro' => ReservaGrupal::fechaCobro($saldos),
            'limite'      => self::limite($saldos),
            'retencion'   => $saldos[0]['retencion_menos_de_15'],
        ];
    }

    //El último día para pagar el saldo del grupo (#75): la fecha de cobro más temprana, sin días de gracia, y nunca
    //después del ingreso más temprano (CobroDelSaldo::limiteDePago)
    private static function limite(array $aPagar): ?string
    {
        $fechaCobro = ReservaGrupal::fechaCobro($aPagar);
        return $fechaCobro === null ? null : CobroDelSaldo::limiteDePago($fechaCobro, min(array_column($aPagar, 'fecha_ingreso')));
    }
}
