<?php

namespace App\Services;

//Cómo terminó la confirmación de un pago (PagoService::confirmar), para que el controller lo responda:
//  - confirmado (200): el pago entró
//  - pendiente (202): la transacción todavía no está en un bloque; el front vuelve a preguntar
//  - fallido (402): no se pudo cobrar; el huésped puede volver a pagar
//Los demás problemas (la reserva no existe, ya está pagada…) no son un resultado: son un ErrorDeNegocio.
final class ResultadoDelPago
{
    //$codigo: el código HTTP con el que se responde · $cuerpo: lo que se responde en JSON
    private function __construct(public readonly int $codigo, public readonly array $cuerpo)
    {
    }

    //El pago entró
    public static function confirmado(array $cuerpo): self
    {
        return new self(200, $cuerpo);
    }

    //La red todavía no confirmó la transacción: no se guardó nada
    public static function pendiente(): self
    {
        return new self(202, ['pendiente' => true, 'mensaje' => 'La transacción todavía no se confirmó en la red. Esperá unos segundos y volvé a intentar']);
    }

    //El pago falló: el cuerpo trae el error, el motivo y hasta cuándo puede volver a pagar
    public static function fallido(array $cuerpo): self
    {
        return new self(402, $cuerpo);
    }
}
