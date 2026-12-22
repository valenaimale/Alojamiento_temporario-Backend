<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Database\Conexion;
use App\Validacion\ValidadorFechas;
use App\Validacion\PlazoIngreso;
use App\Validacion\VencimientoReserva;
use App\Request\Respuesta;

//La agenda de estadías (RF-10): los ingresos y egresos de las unidades de quien recibe a los huéspedes.
//La usan el operador (sus unidades asignadas), el propietario (las suyas) y el administrador (las que administra):
//los tres registran el ingreso y el egreso, haya operador o no. Nunca muestra montos (RN-19).
class AgendaOperadorController
{
    //GET /operador/agenda: las reservas en curso y próximas (pendientes y confirmadas) de sus unidades,
    //También incluye estadías abiertas atrasadas y egresos de hoy. El front agrupa los hechos por día.
    public function ver()
    {
        Autorizacion::requiereSesion();
        $condicion = EstadiasController::condicionDeUnidad($_SESSION['usuario']['rol']);
        if ($condicion === null) {
            Respuesta::error('No tenés permiso para hacer esto', 403);
            return;
        }

        //Las estadías sin egreso real siguen visibles aunque pase su egreso previsto.
        $consulta = Conexion::obtener()->prepare(
            "SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.monto_faltante, h.nombre AS huesped,
                    u.id AS unidad_id, u.nombre AS unidad_nombre, u.direccion, u.hora_check_in, u.hora_check_out,
                    l.nombre AS localidad, l.provincia,
                    e.ingreso_en, e.egreso_en, e.estado_ingreso, e.notas_ingreso, e.estado_egreso, e.notas_egreso,
                    (SELECT COUNT(*) FROM huespedes_reserva g WHERE g.reserva_id = r.id) AS huespedes_cargados
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN localidades l ON l.id = u.localidad_id
             JOIN usuarios h ON h.id = r.huesped_id
             LEFT JOIN estadias e ON e.reserva_id = r.id
             WHERE $condicion AND r.extiende_reserva_id IS NULL AND r.cambio_de_reserva_id IS NULL AND (
                 ((r.estado = 'confirmada' OR " . VencimientoReserva::pendienteVigente('r') . ")
                  AND (r.fecha_egreso >= ? OR (e.ingreso_en IS NOT NULL AND e.egreso_en IS NULL)))
                 OR (r.estado = 'finalizada' AND e.egreso_en >= ?)
             )
             ORDER BY r.fecha_ingreso, r.id"
        );
        $hoy = ValidadorFechas::hoy();
        $consulta->execute([$_SESSION['usuario']['id'], $hoy->format('Y-m-d'), $hoy->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);

        $filas = $consulta->fetchAll();
        $extensiones = [];
        if ($filas) {
            $marcadores = implode(', ', array_fill(0, count($filas), '?'));
            $consultaExtensiones = Conexion::obtener()->prepare(
                "SELECT id, extiende_reserva_id, fecha_ingreso, fecha_egreso, estado FROM reservas
                 WHERE extiende_reserva_id IN ($marcadores) AND estado IN ('confirmada', 'finalizada')
                 ORDER BY fecha_ingreso, id"
            );
            $consultaExtensiones->execute(array_column($filas, 'id'));
            foreach ($consultaExtensiones->fetchAll() as $extension) {
                $extensiones[(int) $extension['extiende_reserva_id']][] = [
                    'id' => (int) $extension['id'],
                    'ingreso' => $extension['fecha_ingreso'],
                    'egreso' => $extension['fecha_egreso'],
                    'noches' => ValidadorFechas::noches(ValidadorFechas::fecha($extension['fecha_ingreso']), ValidadorFechas::fecha($extension['fecha_egreso'])),
                    'estado' => $extension['estado'],
                ];
            }
        }
        $ahora = VencimientoReserva::ahora();
        $reservas = [];
        foreach ($filas as $fila) {
            $deLaReserva = $extensiones[(int) $fila['id']] ?? [];
            $egreso = $fila['fecha_egreso'];
            foreach ($deLaReserva as $extension) $egreso = max($egreso, $extension['egreso']);
            $limite = !$fila['ingreso_en'] ? PlazoIngreso::limiteIso($fila['fecha_ingreso'], $fila['hora_check_in']) : null;
            $saldoPagado = $fila['monto_faltante'] !== null && bccomp($fila['monto_faltante'], '0', 2) <= 0;
            $cargados = (int) $fila['huespedes_cargados'];
            //el libro se carga desde el día de ingreso hasta que se registra el egreso (lo carga quien recibe)
            $libroAbierto = $fila['estado'] === 'confirmada' && $fila['fecha_ingreso'] <= $hoy->format('Y-m-d') && $fila['egreso_en'] === null;
            $reservas[] = [
                'id'       => (int) $fila['id'],
                'estado'   => $fila['estado'],
                'ingreso'  => $fila['fecha_ingreso'],
                'egreso'   => $egreso,
                'egreso_original' => $fila['fecha_egreso'],
                'extensiones' => $deLaReserva,
                'limite_ingreso' => $limite,
                'noches'   => ValidadorFechas::noches(ValidadorFechas::fecha($fila['fecha_ingreso']), ValidadorFechas::fecha($egreso)),
                'personas' => (int) $fila['cantidad_personas'],
                'huesped'  => $fila['huesped'],
                'estadia'  => EstadiasController::datos($fila),
                'saldo_pagado' => $saldoPagado,
                'huespedes_cargados' => $cargados,
                'puede_cargar_huespedes' => $libroAbierto,
                //sin al menos el titular en el libro no se registra el ingreso
                'puede_registrar_ingreso' => $fila['estado'] === 'confirmada' && !$fila['ingreso_en'] && $saldoPagado && $cargados > 0 && !PlazoIngreso::vencido($fila['fecha_ingreso'], $fila['hora_check_in'], $ahora) && $fila['fecha_ingreso'] <= $hoy->format('Y-m-d'),
                'puede_registrar_egreso' => $fila['estado'] === 'confirmada' && $fila['ingreso_en'] !== null && $fila['egreso_en'] === null,
                'unidad'   => [
                    'id'        => (int) $fila['unidad_id'],
                    'nombre'    => $fila['unidad_nombre'],
                    'hora_check_in' => substr($fila['hora_check_in'], 0, 5),
                    'hora_check_out' => substr($fila['hora_check_out'], 0, 5),//hasta qué hora se queda el que sale
                    'direccion' => $fila['direccion'],//el operador va a la unidad: necesita la dirección
                    'localidad' => $fila['localidad'],
                    'provincia' => $fila['provincia'],
                ],
            ];
        }

        Respuesta::json(['reservas' => $reservas]);
    }
}
