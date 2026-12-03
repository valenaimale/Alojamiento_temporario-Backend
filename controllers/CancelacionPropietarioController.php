<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Services\CancelacionService;
use App\Services\ExcepcionService;

//Lo que el PROPIETARIO puede hacer con las reservas de sus unidades (L2-19, decisiones #63 a #66):
//  - cancelar una reserva, con un motivo: se le devuelve al huésped TODO lo que pagó, seña y saldo;
//  - darle una excepción al huésped que canceló: devolverle, en las 48 hs siguientes, lo que quiera de su parte de
//    lo retenido.
//Solo el propietario: el administrador de la unidad no cancela ni da excepciones (#66).
//Solo la parte HTTP: exige el rol, valida la forma de lo que manda el front y responde. Las reglas y los pasos están en
//CancelacionService y ExcepcionService; si una regla no deja seguir, lanzan ErrorDeNegocio y lo responde el Router.
class CancelacionPropietarioController
{
    private const MOTIVO_MINIMO = 5;
    private const MOTIVO_MAXIMO = 500;

    //POST /unidades/reservas/cancelar: {"reserva_id", "motivo"}. El propietario cancela una reserva de su unidad.
    //Una pendiente se cancela sin devolución; una confirmada (antes del ingreso), devolviéndole todo al huésped.
    public function cancelar()
    {
        Autorizacion::requiere('propietario');
        $datos = Request::datosJson();

        $motivo = is_string($datos['motivo'] ?? null) ? trim($datos['motivo']) : '';
        $largo = mb_strlen($motivo);
        if ($largo < self::MOTIVO_MINIMO || $largo > self::MOTIVO_MAXIMO) {
            return Respuesta::error('Contale al huésped por qué cancelás (de ' . self::MOTIVO_MINIMO . ' a ' . self::MOTIVO_MAXIMO . ' caracteres)', 422);
        }

        Respuesta::json((new CancelacionService())->cancelarComoPropietario(
            (int) $_SESSION['usuario']['id'],
            Request::entero($datos['reserva_id'] ?? null),
            $motivo,
        ));
    }

    //GET /unidades/reservas/excepcion?reserva_id=12: lo que el propietario necesita para decidir la excepción:
    //cuánto se retuvo, cuánto puede devolver como máximo (su parte), hasta cuándo, y si puede. No cambia nada.
    public function verExcepcion()
    {
        Autorizacion::requiere('propietario');
        $id = Request::entero(Request::parametroGet('reserva_id'));
        if ($id === null) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        Respuesta::json((new ExcepcionService())->ver((int) $_SESSION['usuario']['id'], $id));
    }

    //POST /unidades/reservas/excepcion: {"reserva_id", "monto"}. El propietario le devuelve al huésped que canceló
    //$monto pesos de su parte de lo retenido (#65). Sale con la liquidación de la reserva, en los próximos minutos.
    public function darExcepcion()
    {
        Autorizacion::requiere('propietario');
        $datos = Request::datosJson();
        $id = Request::entero($datos['reserva_id'] ?? null);
        if ($id === null) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        Respuesta::json(['ok' => (new ExcepcionService())->dar((int) $_SESSION['usuario']['id'], $id, $datos['monto'] ?? null)]);
    }

    //POST /unidades/reservas/excepcion/renunciar: {"reserva_id"}. El propietario decide no devolver nada más: se
    //aplica la política tal cual y la cancelada se liquida enseguida, sin esperar las 48 hs.
    public function renunciarExcepcion()
    {
        Autorizacion::requiere('propietario');
        $datos = Request::datosJson();
        $id = Request::entero($datos['reserva_id'] ?? null);
        if ($id === null) {
            return Respuesta::error('No encontramos esa reserva', 404);
        }
        Respuesta::json(['ok' => (new ExcepcionService())->renunciar((int) $_SESSION['usuario']['id'], $id)]);
    }
}
