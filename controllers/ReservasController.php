<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Autorizacion\PermisosUnidad;
use App\Request\Request;
use App\Request\Respuesta;
use App\Services\ReservaService;
use App\Validacion\Estadia;

//Las reservas de la plataforma (Épica 4): crear, listar y cancelar.
//Solo la parte HTTP: exige el rol, valida la forma de lo que manda el front y responde. Las reglas y los pasos están
//en ReservaService (ver docs/arquitectura.md); si una regla no deja seguir, el service lanza un ErrorDeNegocio y lo
//responde el Router.
class ReservasController
{
    //POST /reservas/crear: {"unidad_id", "ingreso", "egreso", "personas", "acepta_politica": true}
    //Reserva un huésped (o un propietario, que también es huésped) con el mail verificado.
    public function crear()
    {
        Autorizacion::requiere('huesped');
        Autorizacion::requiereMailVerificado();
        if (trim((string) ($_SESSION['usuario']['dni'] ?? '')) === '') {
            return Respuesta::error('Completá tu DNI para reservar');
        }
        $datos = Request::datosJson();

        $unidadId = Request::entero($datos['unidad_id'] ?? null);
        if ($unidadId === null) {
            return Respuesta::error('No encontramos ese alojamiento', 404);
        }
        $fechas = Estadia::validarFechas((string) ($datos['ingreso'] ?? ''), (string) ($datos['egreso'] ?? ''));
        if (isset($fechas['error'])) {
            return Respuesta::error($fechas['error']);
        }
        $personas = Request::entero($datos['personas'] ?? null, 1, 50);
        if ($personas === null) {
            return Respuesta::error('Indicá cuántas personas van a ser (de 1 a 50)');
        }
        if (($datos['acepta_politica'] ?? null) !== true) {
            return Respuesta::error('Para reservar tenés que aceptar la política de cancelación');
        }

        //quién reserva sale siempre de la sesión
        Respuesta::json((new ReservaService())->crear((int) $_SESSION['usuario']['id'], $unidadId, $fechas, $personas), 201);
    }

    //GET /reservas/mias: las reservas del huésped logueado (todas, también las canceladas y expiradas), de la más nueva
    //a la más vieja. Cada una con su alojamiento, si se puede pagar la seña o cancelar, y hasta cuándo se puede pagar.
    public function mias()
    {
        Autorizacion::requiere('huesped');

        Respuesta::json((new ReservaService())->misReservas((int) $_SESSION['usuario']['id']));
    }

    //GET /reservas/cancelacion?reserva_id=12: cuánto se le devolvería al huésped si cancela ahora, según el tramo
    //de la política (L2-3: lo ve antes de confirmar). No cambia nada.
    public function cancelacion()
    {
        Autorizacion::requiere('huesped');
        $reservaId = Request::entero(Request::parametroGet('reserva_id'));

        Respuesta::json((new ReservaService())->cancelacion((int) $_SESSION['usuario']['id'], $reservaId));
    }

    //POST /reservas/cancelar: {"reserva_id"}. El huésped cancela su reserva y las noches quedan libres; si ya pagó,
    //se le devuelve lo que corresponde según la política (ReservaService::cancelar).
    public function cancelar()
    {
        Autorizacion::requiere('huesped');
        $datos = Request::datosJson();
        $reservaId = Request::entero($datos['reserva_id'] ?? null);

        Respuesta::json((new ReservaService())->cancelar((int) $_SESSION['usuario']['id'], $reservaId));
    }

    //GET /unidades/reservas?id=5: las reservas en curso y próximas de una unidad, y al propietario además las
    //canceladas y los no-show recientes. Las ven el propietario y el administrador asignado.
    public function deLaUnidad()
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::parametroGet('id'));//si no puede, responde y corta acá

        Respuesta::json((new ReservaService())->deLaUnidad($unidad));
    }
}
