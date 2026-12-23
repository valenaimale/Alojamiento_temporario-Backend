<?php

namespace App\Services;

use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use App\Mail\AvisoPagoMail;
use App\Mail\NoShowMail;
use App\Log\Evento;
use App\Repository\PagoRepository;
use App\Repository\ReservaRepository;
use App\Validacion\Liquidacion;
use App\Validacion\VencimientoReserva;

//La excepción del propietario a la retención (L2-19, decisiones #64 a #66 de docs/pagos-decisiones.md).
//Cuando un huésped cancela (o la plataforma cancela por el saldo vencido) y la política retiene algo, el propietario
//tiene 48 hs para devolverle al huésped lo que quiera de lo retenido, pero solo de SU parte: el administrador y la
//plataforma cobran siempre su comisión (Liquidacion::retenidoYMaximo). Se da una sola vez por reserva.
//
//El no-show también la habilita (#67): se trata igual que una cancelación del huésped con todo pagado, y las 48 hs
//corren desde no_show_en, el momento en que el sistema marcó la reserva (App\Validacion\NoShow).
//
//La excepción no se manda sola: queda anotada en la reserva y sale con la liquidación de la cancelada, en la misma
//transacción liquidar() (PagoDeLiquidacion), en los próximos minutos. Mientras corren las 48 hs, la cancelada no se
//liquida, así lo retenido sigue en el contrato.
//
//Lo usan CancelacionPropietarioController y ReservaService (la lista de canceladas de la unidad). Si una regla no deja
//seguir, lanza ErrorDeNegocio y lo responde el Router.
class ExcepcionService
{
    //Lo que el propietario necesita para decidir la excepción de su reserva (ver estado()). 404 si no existe o es de otro.
    public function ver(int $propietarioId, int $reservaId): array
    {
        return $this->estado($this->reservaDelPropietario($reservaId, $propietarioId));
    }

    //Todo lo que el propietario necesita ver para decidir: hasta cuándo puede, cuánto se retuvo, cuánto puede devolver
    //como máximo, si ya la dio, y por qué no puede (si no puede). Los montos van en pesos.
    //$reserva: la de ReservaRepository::paraExcepcion (o una fila con las mismas columnas).
    public function estado(array $reserva): array
    {
        $hasta = self::hasta($reserva);
        $montos = Liquidacion::retenidoYMaximo((int) $reserva['id']) ?? ['retenido' => '0.00', 'maximo' => '0.00'];
        $problema = match (true) {
            //la cancelada del huésped y el no-show son los dos casos con retención que habilitan la excepción (#64, #67)
            !in_array($reserva['estado'], ['cancelada', 'no_show'], true)
                                                                => 'La reserva no está cancelada ni quedó como no-show',
            $hasta === null                                     => 'Solo se puede dar una excepción cuando cancela el huésped',
            $reserva['excepcion'] !== null                      => 'Ya le diste una excepción a esta reserva',
            $reserva['excepcion_en'] !== null                   => 'Ya decidiste no devolverle nada al huésped',
            (bool) $reserva['liquidada']                        => 'Esta reserva ya se liquidó',
            $hasta <= VencimientoReserva::ahora()               => 'Pasaron las ' . Liquidacion::HORAS_EXCEPCION . ' hs para dar una excepción',
            bccomp($montos['maximo'], '0', 2) <= 0              => 'No se retuvo nada que puedas devolver',
            default                                             => null,
        };
        return [
            'reserva_id'   => (int) $reserva['id'],
            'retenido'     => $montos['retenido'],
            'maximo'       => $montos['maximo'],
            'hasta'        => $hasta === null ? null : str_replace(' ', 'T', $hasta) . 'Z',
            'excepcion'    => $reserva['excepcion'],
            //true si el propietario decidió no devolver nada (excepcion_en anotada, sin monto): ya no se espera
            'renuncio'     => $reserva['excepcion'] === null && $reserva['excepcion_en'] !== null,
            'puede'        => $problema === null,
            'motivo'       => $problema,
        ];
    }

    //Da la excepción de $monto pesos a la reserva $reservaId del propietario $propietarioId. Lanza 404 si no existe o
    //es de otro, 409 si ya no se puede y 422 si el monto no es válido. Si se dio, se genera enseguida la liquidación de
    //la cancelada (el cron la paga). Devuelve el mensaje para el propietario.
    public function dar(int $propietarioId, int $reservaId, mixed $monto): string
    {
        if (!is_string($monto) && !is_int($monto) && !is_float($monto) || !preg_match('/^\d{1,10}(\.\d{1,2})?$/', (string) $monto)) {
            throw new ErrorDeNegocio('El monto tiene que ser un número en pesos, con hasta 2 decimales', 422);
        }
        $monto = bcadd((string) $monto, '0', 2);
        if (bccomp($monto, '0', 2) <= 0) {
            throw new ErrorDeNegocio('El monto tiene que ser mayor que cero', 422);
        }

        $reserva = Conexion::enTransaccion(function () use ($reservaId, $propietarioId, $monto) {
            //traba la reserva: si llegan dos pedidos juntos, el segundo ya la ve con la excepción
            [$reserva, $estado] = $this->decidible($reservaId, $propietarioId);
            $maximo = $estado['maximo'];
            if (bccomp($monto, $maximo, 2) > 0) {
                throw new ErrorDeNegocio('Podés devolver hasta $' . number_format((float) $maximo, 2, ',', '.')
                    . ': es lo que te toca a vos de lo retenido (el administrador y la plataforma cobran su comisión)', 422);
            }
            ReservaRepository::anotarExcepcion($reservaId, $monto, VencimientoReserva::ahora());
            //el aviso dice el total devuelto: lo de la política (ya devuelto al cancelar) más esta excepción
            $devueltoAntes = PagoRepository::devueltoAlHuesped($reservaId);
            Evento::registrar('reserva.excepcion_dada', ['reserva_id' => $reservaId, 'usuario_id' => (int) $reserva['huesped_id']],
                ['excepcion' => $monto, 'devuelto_antes' => $devueltoAntes]);
            return [$reserva, $devueltoAntes];
        });
        [$reserva, $devueltoAntes] = $reserva;

        //ya no hay que esperar las 48 hs: se liquida ahora (si la devolución ya se confirmó) y el cron la paga
        Liquidacion::generar($reservaId);
        //el aviso del no-show va en NoShowMail: lo que se retuvo no viene de una cancelación del huésped (#67)
        $huesped = ['id' => $reserva['huesped_id'], 'nombre' => $reserva['huesped_nombre'], 'mail' => $reserva['huesped_mail']];
        if ($reserva['estado'] === 'no_show') {
            NoShowMail::excepcionAlHuesped($huesped, $reserva['unidad_nombre'], $monto);
        } else {
            AvisoPagoMail::excepcionAlHuesped($huesped, $reserva['unidad_nombre'], $monto, $devueltoAntes);
        }
        return 'Listo: le devolvemos $' . number_format((float) $monto, 2, ',', '.')
            . ' al huésped. Le llega en los próximos minutos, junto con tu liquidación';
    }

    //El propietario decide no devolver nada más: se aplica la política de cancelación tal cual, sin esperar las 48 hs.
    //Queda anotado como excepcion_en con la fecha y excepcion en NULL (no hay monto). Desde ahí ya no puede dar una
    //excepción, y la cancelada se liquida enseguida. Lanza lo mismo que dar(); devuelve el mensaje para el propietario.
    public function renunciar(int $propietarioId, int $reservaId): string
    {
        Conexion::enTransaccion(function () use ($reservaId, $propietarioId) {
            //traba la reserva: si a la vez llega una excepción, la segunda en llegar ve la decisión ya tomada
            $this->decidible($reservaId, $propietarioId);
            ReservaRepository::anotarExcepcion($reservaId, null, VencimientoReserva::ahora());
        });

        //ya no hay que esperar las 48 hs: se liquida ahora (si la devolución ya se confirmó) y el cron la paga
        Liquidacion::generar($reservaId);
        return 'Listo: se aplica la política de cancelación. Tu parte de lo retenido te llega en los próximos minutos';
    }

    //La reserva del propietario, trabada (dentro de una transacción), si todavía puede decidir la excepción, junto con
    //su estado(): [reserva, estado]. Lanza 404 si no existe o es de otro, y 409 con el motivo si ya no puede.
    private function decidible(int $reservaId, int $propietarioId): array
    {
        $reserva = $this->reservaDelPropietario($reservaId, $propietarioId, true);
        $estado = $this->estado($reserva);
        if (!$estado['puede']) {
            throw new ErrorDeNegocio($estado['motivo'], 409);
        }
        return [$reserva, $estado];
    }

    //La reserva del propietario con lo que hace falta para la excepción. Lanza 404 si no existe o es de otro (la de
    //otro propietario "no existe": así nadie averigua reservas ajenas probando números).
    private function reservaDelPropietario(int $reservaId, int $propietarioId, bool $trabar = false): array
    {
        return ReservaRepository::paraExcepcion($reservaId, $propietarioId, $trabar)
            ?? throw new ErrorDeNegocio('No encontramos esa reserva', 404);
    }

    //Hasta cuándo puede dar la excepción ('AAAA-MM-DD HH:MM:SS', UTC), o null si no corresponde (la reserva no está
    //cancelada ni es un no-show, no la canceló el huésped ni la plataforma, o se canceló antes de que existiera la
    //excepción). En una cancelada, las 48 hs corren desde cancelada_en; en un no-show, desde no_show_en (#67).
    private static function hasta(array $reserva): ?string
    {
        $desde = match (true) {
            $reserva['estado'] === 'no_show'   => $reserva['no_show_en'] ?? null,
            $reserva['estado'] === 'cancelada' => in_array($reserva['cancelada_por'], ['huesped', 'plataforma'], true)
                ? $reserva['cancelada_en']
                : null,
            default                            => null,
        };
        if ($desde === null) {
            return null;
        }
        return (new \DateTimeImmutable($desde, new \DateTimeZone('UTC')))
            ->modify('+' . Liquidacion::HORAS_EXCEPCION . ' hours')->format('Y-m-d H:i:s');
    }
}
