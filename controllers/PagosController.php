<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Services\PagoService;

//Los pagos de una reserva: la seña (L2-28) y el saldo (L2-6), con el aviso si fallan (L2-30, RF-26).
//Solo la parte HTTP: exige el rol, valida la forma de lo que manda el front y responde. Las reglas y los pasos de
//cada pago están en PagoService (ver docs/arquitectura.md); si una regla no deja pagar, el service lanza un
//ErrorDeNegocio y lo responde el Router.
class PagosController
{
    private const TIPOS = ['sena', 'saldo'];

    //GET /pagos/sena?reserva_id=12: el monto de la seña (en pesos y en wei), hasta cuándo se puede pagar
    //y los datos que necesita el front para armar la transacción.
    public function sena()
    {
        $this->datosParaPagar('sena');
    }

    //GET /pagos/saldo?reserva_id=12: lo mismo para el saldo, con su fecha de cobro
    public function saldo()
    {
        $this->datosParaPagar('saldo');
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

        $txHash = $datos['tx_hash'] ?? null;
        if (!is_string($txHash) || preg_match('/^0x[0-9a-fA-F]{64}$/', $txHash) !== 1) {
            return Respuesta::error('El hash de la transacción no es válido');
        }
        $tipo = $datos['tipo'] ?? null;
        if ($tipo !== null && !in_array($tipo, self::TIPOS, true)) {
            return Respuesta::error('El tipo de pago tiene que ser sena o saldo');
        }

        $resultado = (new PagoService())->confirmar(
            $_SESSION['usuario'],
            Request::entero($datos['reserva_id'] ?? null),
            strtolower($txHash),//el mismo hash en mayúsculas es la misma transacción
            $tipo,
        );
        Respuesta::json($resultado->cuerpo, $resultado->codigo);
    }

    //Responde lo que necesita el front para pagar la seña o el saldo de una reserva del huésped logueado
    private function datosParaPagar(string $tipo)
    {
        Autorizacion::requiere('huesped');
        $reservaId = Request::entero(Request::parametroGet('reserva_id'));

        Respuesta::json((new PagoService())->datosParaPagar((int) $_SESSION['usuario']['id'], $reservaId, $tipo));
    }
}
