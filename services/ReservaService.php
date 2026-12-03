<?php

namespace App\Services;

use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use App\Repository\ReservaRepository;
use App\Repository\UnidadRepository;
use App\Validacion\CambioDeFechas;
use App\Validacion\Estadia;
use App\Validacion\Extension;
use App\Validacion\Liquidacion;
use App\Validacion\NuevaReserva;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;
use App\Validacion\VerificadorBlockchain;

//Las reservas de la plataforma (Épica 4): crearlas, listarlas y cancelarlas.
//La reserva se crea 'pendiente' y guarda sus noches durante minutos_bloqueo_reserva, mientras el huésped paga la seña
//(PagoService). Pagada, pasa a 'confirmada'; si no paga a tiempo, deja de ocupar y se ve 'expirada'
//(VencimientoReserva). La seña es de al menos el 1 % (decisión #52).
//Las reglas de las fechas, el precio y las noches ocupadas están en Estadia: las mismas que ve el huésped en el detalle.
//
//Lo usa ReservasController. Si una regla no deja seguir, lanza ErrorDeNegocio y la responde el Router.
class ReservaService
{
    private const CAMBIO_A_MITAD = 'La reserva cambió mientras la cancelabas: actualizá la página';

    //$cancelaciones: el que cancela y devuelve (CancelacionService); por defecto, uno con el firmador configurado
    public function __construct(private ?CancelacionService $cancelaciones = null)
    {
    }

    //El service de las cancelaciones, creado la primera vez que se lo necesita
    private function cancelaciones(): CancelacionService
    {
        return $this->cancelaciones ??= new CancelacionService();
    }

    //Reserva una unidad para el huésped: la deja pendiente, guardando sus noches mientras paga la seña.
    //$fechas: ['ingreso', 'egreso'] ya validadas (Estadia::validarFechas). Devuelve el cuerpo de la respuesta (201).
    public function crear(int $huespedId, int $unidadId, array $fechas, int $personas): array
    {
        [$unidad, $reservaId, $estadia, $sena, $expiraEn] = Conexion::enTransaccion(function () use ($huespedId, $unidadId, $fechas, $personas) {
            //primera lectura de la transacción: traba la unidad (ver UnidadRepository::trabarParaReservar)
            $unidad = UnidadRepository::trabarParaReservar($unidadId);
            $this->asegurarQueSePuedeReservar($unidad, $huespedId, $personas);
            $estadia = Estadia::calcular($unidadId, $fechas['ingreso'], $fechas['egreso']);
            if (!$estadia['disponible']) {
                throw new ErrorDeNegocio($estadia['motivo'], 409);
            }

            //importe, seña y política se copian de la unidad: son las condiciones que el huésped acepta ahora.
            //"Ahora" en UTC como el servidor, calculado en PHP (la base local puede tener otra zona horaria).
            $ahora = VencimientoReserva::ahora();
            $sena = Estadia::senaAlReservar($estadia['precio_total'], $unidad['porcentaje_sena'], $fechas['ingreso']);//el total con 5 días o menos (#75)
            //Toda reserva nace pendiente y se confirma al pagar la seña (decisión #52: la seña es de al menos el 1 %).
            //Una seña de $0 no se podría pagar con el contrato, que rechaza los pagos sin ETH.
            if (bccomp($sena, '0', 2) <= 0) {
                throw new ErrorDeNegocio('El total de la estadía es demasiado bajo para cobrar la seña', 422);
            }
            $expiraEn = VencimientoReserva::vencimientoDesdeAhora();
            //lo que se copia de la unidad está en NuevaReserva (lo comparte con cada unidad de una reserva grupal)
            $reservaId = NuevaReserva::insertar($unidad, $huespedId, $fechas['ingreso'], $fechas['egreso'],
                $personas, $estadia, $sena, $ahora, $expiraEn);
            return [$unidad, $reservaId, $estadia, $sena, $expiraEn];
        });

        return [
            'ok'      => "Reservaste {$unidad['nombre']}: pagá la seña antes de las " . VencimientoReserva::horaArgentina($expiraEn) . ' para confirmarla',
            'reserva' => [
                'id'            => $reservaId,
                'estado'        => 'pendiente',
                'ingreso'       => $fechas['ingreso']->format('Y-m-d'),
                'egreso'        => $fechas['egreso']->format('Y-m-d'),
                'noches'        => $estadia['noches'],
                'personas'      => $personas,
                'importe_sin_descuento' => $estadia['importe_sin_descuento'],
                'porcentaje_descuento'  => $estadia['porcentaje_descuento'],
                'importe_total' => $estadia['precio_total'],
                'importe_sena'  => $sena,
                'vence_en'      => VencimientoReserva::venceEnIso('pendiente', $expiraEn),
            ],
        ];
    }

    //Las reservas del huésped (todas, también las canceladas y expiradas), de la más nueva a la más vieja. Cada una con
    //su alojamiento, qué puede hacer con ella (pagar, cancelar, extender, cambiar fechas) y hasta cuándo puede pagar.
    public function misReservas(int $huespedId): array
    {
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        //los cambios de fecha (RF-27): la reserva de pago de un cambio no viene suelta, sino dentro de la original
        $cambios = CambioDeFechas::deLasReservasDe($huespedId);
        $reservas = [];
        foreach (ReservaRepository::paraMisReservas($huespedId) as $fila) {
            $estado = VencimientoReserva::estadoVisible($fila['estado'], $fila['bloqueo_expira_en']);
            $cambioPendiente = $cambios['pendientes'][(int) $fila['id']] ?? null;
            $datos = self::datosDe($fila);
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
        return ['reservas' => $reservas];
    }

    //Cuánto se le devolvería al huésped si cancela ahora, según el tramo de la política (L2-3: lo ve antes de
    //confirmar). No cambia nada.
    public function cancelacion(int $huespedId, ?int $reservaId): array
    {
        $reserva = $this->cancelable($huespedId, $reservaId);
        return [
            'reserva_id' => (int) $reserva['id'],
            'estado'     => VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']),
        ] + self::datosDevolucion($this->cancelaciones()->devolucion($reserva));
    }

    //El huésped cancela su reserva y las noches quedan libres:
    //  - pendiente: todavía no pagó nada, no hay devolución.
    //  - confirmada (antes del ingreso): se retiene el % de la seña del tramo y se le devuelve el resto, más el saldo
    //    si ya lo pagó (Devolucion). La devolución la manda la plataforma al contrato con devolver(...) y queda en
    //    pagos con tipo 'devolucion'. Antes se le avisa al propietario (L2-18).
    //La reserva se cancela primero y la devolución se manda después: si la red falla, la reserva queda cancelada igual
    //y la devolución queda 'pendiente', sin tx_hash, para reintentarla.
    public function cancelar(int $huespedId, ?int $reservaId): array
    {
        $reserva = $this->cancelable($huespedId, $reservaId);

        if (VencimientoReserva::estadoVisible($reserva['estado'], $reserva['bloqueo_expira_en']) === 'pendiente') {
            //si llegan dos pedidos juntos, o se paga la seña al mismo tiempo, solo cambia si sigue pendiente (si no, 409)
            $this->cancelaciones()->cancelarPendiente((int) $reserva['id'], 'huesped');
            return ['ok' => 'Cancelaste la reserva: esas noches quedaron libres'];
        }

        //La cancelación con devolución es la misma que la automática del saldo vencido (CancelacionService).
        //Al trabar la reserva se vuelve a mirar que siga siendo del huésped y cancelable.
        $resultado = $this->cancelaciones()->cancelarConDevolucion((int) $reserva['id'], fn (array $trabada) =>
            (int) $trabada['huesped_id'] === $huespedId && CancelacionService::problema($trabada) === null);
        if ($resultado === null) {
            throw new ErrorDeNegocio(self::CAMBIO_A_MITAD, 409);
        }
        ['devolucion' => $devolucion, 'pago_id' => $pagoId, 'envio' => $envio, 'red' => $red] = $resultado;
        $enCamino = $pagoId !== null && ($envio === null || !$envio->confirmada);

        $monto = '$' . number_format((float) $devolucion['devolucion'], 2, ',', '.');
        $ok = match (true) {
            $pagoId === null => 'Cancelaste la reserva: esas noches quedaron libres. Según la política de cancelación, no corresponde devolución',
            $enCamino        => "Cancelaste la reserva: esas noches quedaron libres. La devolución de $monto está en proceso: te avisamos por mail",
            default          => "Cancelaste la reserva: esas noches quedaron libres. Te devolvimos $monto a tu billetera",
        };
        return [
            'ok'         => $ok,
            'devolucion' => self::datosDevolucion($devolucion) + [
                'estado'  => $pagoId === null ? null : ($envio !== null && $envio->confirmada ? 'confirmado' : 'pendiente'),
                'tx_hash' => $envio?->txHash,
                //la red de la devolución: con 84532 (Base Sepolia) el front enlaza la transacción en BaseScan
                'red'      => $pagoId === null ? null : $red,
                'simulado' => $pagoId === null ? null : $red !== VerificadorBlockchain::RED_BASE_SEPOLIA,
            ],
        ];
    }

    //Las reservas en curso y próximas de una unidad (pendientes y confirmadas), de la más cercana a la más lejana,
    //para el propietario y el administrador asignado. Del huésped va solo el nombre.
    //Al propietario, además, las que canceló el huésped (o la plataforma) y los no-show (#67) de las últimas 48 hs,
    //para darle una excepción (#64). El administrador no las ve: no puede darla.
    //$unidad: la que devuelve PermisosUnidad::delPropietarioOAdministrador (con 'es_propietario').
    public function deLaUnidad(array $unidad): array
    {
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');//"en curso y próximas": el egreso es de hoy en adelante
        $reservas = [];
        foreach (ReservaRepository::enCursoYProximasDeLaUnidad((int) $unidad['id'], $hoy) as $fila) {
            $esExtension = $fila['extiende_reserva_id'] !== null;
            $reservas[] = self::datosDe($fila) + [
                'huesped'        => $fila['huesped'],
                //una extensión (#70) apunta a la reserva que extiende; null si no es una extensión
                'extiende_reserva_id' => $esExtension ? (int) $fila['extiende_reserva_id'] : null,
                //si es parte de una reserva grupal (US4.4). El administrador ve además con qué otras unidades se reservó;
                //el propietario no, porque pueden ser de otros dueños
                'grupal'         => $fila['grupo_id'] !== null,
                'grupo_unidades' => $fila['grupo_id'] === null || $unidad['es_propietario'] ? null
                    : ReservaRepository::otrasUnidadesDelGrupo((int) $fila['grupo_id'], (int) $fila['id']),
                //solo el propietario cancela (#66): una pendiente sin vencer o una confirmada antes del ingreso,
                //salvo una extensión paga, que no se cancela (#70)
                'puede_cancelar' => $unidad['es_propietario']
                    && ($fila['estado'] === 'pendiente' || ($fila['fecha_ingreso'] > $hoy && !$esExtension)),
            ];
        }

        //'motivo': 'cancelacion' o 'no_show'; 'cancelada_en': el momento de la cancelación o del no-show
        $canceladas = [];
        if ($unidad['es_propietario']) {
            foreach (ReservaRepository::canceladasRecientesDeLaUnidad((int) $unidad['id'], Liquidacion::HORAS_EXCEPCION) as $fila) {
                $noShow = $fila['estado'] === 'no_show';
                $canceladas[] = self::datosDe($fila) + [
                    'huesped'       => $fila['huesped'],
                    'motivo'        => $noShow ? 'no_show' : 'cancelacion',
                    'cancelada_por' => $fila['cancelada_por'],//null en un no-show
                    'cancelada_en'  => str_replace(' ', 'T', $noShow ? $fila['no_show_en'] : $fila['cancelada_en']) . 'Z',
                    'excepcion'     => (new ExcepcionService())->estado($fila),
                ];
            }
        }

        return ['reservas' => $reservas, 'canceladas' => $canceladas];
    }

    //La reserva del huésped que se puede cancelar. Lanza 404 si no existe o es de otro (la de otro huésped "no
    //existe": así nadie averigua reservas ajenas probando números), o el problema si no se puede cancelar: se cancela
    //una pendiente sin vencer o una confirmada antes del día del ingreso.
    private function cancelable(int $huespedId, ?int $reservaId): array
    {
        $reserva = ($reservaId === null ? null : ReservaRepository::paraCancelar($reservaId, $huespedId))
            ?? throw new ErrorDeNegocio('No encontramos esa reserva', 404);
        $problema = CancelacionService::problema($reserva);
        if ($problema !== null) {
            throw $problema;
        }
        return $reserva;
    }

    //Lanza el problema si el huésped no puede reservar esa unidad. Una unidad sin publicar "no existe" para el
    //huésped (404), igual que en el detalle.
    private function asegurarQueSePuedeReservar(?array $unidad, int $huespedId, int $personas): void
    {
        if ($unidad === null) {
            throw new ErrorDeNegocio('No encontramos ese alojamiento', 404);
        }
        if ((int) $unidad['propietario_id'] === $huespedId) {
            throw new ErrorDeNegocio('No podés reservar tu propia unidad', 422);
        }
        if (!$unidad['disponible']) {
            throw new ErrorDeNegocio('Este alojamiento no se puede reservar por ahora', 409);
        }
        if ($personas > (int) $unidad['capacidad']) {
            throw new ErrorDeNegocio("Tiene lugar para {$unidad['capacidad']} personas", 422);
        }
    }

    //Lo que ve el huésped de una devolución (sin la billetera ni el tipo de cambio)
    private static function datosDevolucion(array $devolucion): array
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

    //Los datos de una reserva como los devuelve la API (los mismos en todas las listas)
    private static function datosDe(array $fila): array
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
}
