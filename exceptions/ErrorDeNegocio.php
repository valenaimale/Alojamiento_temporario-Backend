<?php

namespace App\Exceptions;

//Una regla del negocio dice que no se puede hacer lo que se pidió: "esa reserva ya venció", "la unidad no está
//libre esas noches". La lanzan los services y los models; el Router la atrapa y responde
//{"error": mensaje} con su código (422 si no se indica), más los datos extra que necesite el front.
//Así no hace falta devolver ['error' => …] y revisarlo en cada capa (ver docs/arquitectura.md).
//
//El mensaje SÍ le llega al usuario: tiene que estar escrito para él y no llevar detalles internos.
class ErrorDeNegocio extends \Exception
{
    private int $codigoHttp;
    private array $extra;

    //$mensaje: lo que ve el usuario · $codigoHttp: 404, 409, 422… · $extra: datos que suma la respuesta
    public function __construct(string $mensaje, int $codigoHttp = 422, array $extra = [], ?\Throwable $anterior = null)
    {
        parent::__construct($mensaje, 0, $anterior);
        $this->codigoHttp = $codigoHttp;
        $this->extra = $extra;
    }

    //El código HTTP con el que se responde
    public function codigoHttp(): int
    {
        return $this->codigoHttp;
    }

    //Los datos que se suman a {"error": …} en la respuesta (por ejemplo, cuánto falta pagar)
    public function extra(): array
    {
        return $this->extra;
    }
}
