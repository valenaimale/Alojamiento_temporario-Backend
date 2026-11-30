<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\CambioDeFechas;
use App\Validacion\ValidadorFechas;
use App\Validacion\VencimientoReserva;

//Cambiar las fechas de una reserva (RF-27, L2-17 y L2-66). La regla está en App\Validacion\CambioDeFechas.
//El contrato de la API está en docs/api/cambio-de-fechas.md.
//Si hay que pagar en el momento, se paga como la seña de la reserva de pago (GET /pagos/sena y POST /pagos/confirmar).
class CambiosDeFechaController
{
    //GET /reservas/cambio-fechas?reserva_id=12&ingreso=2026-12-08&egreso=2026-12-12: la cotización, sin guardar nada
    public function cotizar()
    {
        Autorizacion::requiere('huesped');
        header('Cache-Control: no-store');//el precio y las noches libres cambian

        $resultado = CambioDeFechas::cotizar(
            (int) $_SESSION['usuario']['id'],
            Request::parametroGet('reserva_id'),
            Request::parametroGet('ingreso'),
            Request::parametroGet('egreso')
        );
        if (isset($resultado['error'])) {
            return Respuesta::error($resultado['error'], $resultado['codigo']);
        }
        Respuesta::json($resultado['cotizacion']);
    }

    //POST /reservas/cambio-fechas: {"reserva_id", "ingreso", "egreso"}. Aplica el cambio (200) o crea la reserva de
    //pago si hay que pagar en el momento (201).
    public function confirmar()
    {
        Autorizacion::requiere('huesped');
        $datos = Request::datosJson();

        $resultado = CambioDeFechas::confirmar(
            (int) $_SESSION['usuario']['id'],
            $datos['reserva_id'] ?? null,
            $datos['ingreso'] ?? null,
            $datos['egreso'] ?? null
        );
        if (isset($resultado['error'])) {
            return Respuesta::error($resultado['error'], $resultado['codigo']);
        }

        $cambio = $resultado['cambio'];
        if ($resultado['reserva_pago'] !== null) {
            Respuesta::json([
                'ok'           => 'Pagá la diferencia antes de las ' . VencimientoReserva::horaArgentina($resultado['vence_en_utc'])
                    . ' para confirmar el cambio',
                'cambio'       => $cambio,
                'reserva_pago' => $resultado['reserva_pago'],
            ], 201);
            return;
        }
        Respuesta::json([
            'ok'         => 'Cambiaste las fechas: tu estadía es del ' . ValidadorFechas::fecha($cambio['nuevo']['ingreso'])->format('d/m/Y')
                . ' al ' . ValidadorFechas::fecha($cambio['nuevo']['egreso'])->format('d/m/Y'),
            'cambio'     => $cambio,
            'devolucion' => null,//un cambio nunca devuelve plata (#81)
        ]);
    }
}
