<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Database\Conexion;
use App\Log\Evento;
use App\Request\Request;
use App\Request\Respuesta;
use PDO;

//La pantalla "Actividad" del backoffice: el registro de eventos del negocio (App\Log\Evento), del más nuevo al más
//viejo, con filtros. Es solo de lectura: no hay forma de editar ni borrar eventos desde la app.
class ActividadController
{
    private const POR_PAGINA = 30;
    private const ZONA_ARGENTINA = 'America/Argentina/Buenos_Aires';

    //GET /backoffice/actividad?tipo=&usuario_id=&reserva_id=&desde=&hasta=&pagina= — todos opcionales.
    //usuario_id trae lo que hizo ese usuario y lo que le pasó (por ejemplo, una cancelación automática de su reserva).
    //desde y hasta son días (AAAA-MM-DD) de Argentina, los dos incluidos. Un tipo que no existe se ignora.
    public function listar()
    {
        Autorizacion::requiere('backoffice');

        $tipo      = Request::parametroGet('tipo');
        $usuarioId = Request::enteroDeLaUrl('usuario_id');
        $reservaId = Request::enteroDeLaUrl('reserva_id');
        $pagina    = Request::enteroDeLaUrl('pagina') ?? 1;
        $desde     = $this->inicioDelDia(Request::parametroGet('desde'));
        $hasta     = $this->inicioDelDia(Request::parametroGet('hasta'), 1);
        if ($desde === false || $hasta === false) {
            return Respuesta::error('Elegí una fecha válida', 422);
        }
        if ($desde !== null && $hasta !== null && $desde >= $hasta) {
            return Respuesta::error('La fecha "desde" tiene que ser anterior o igual a "hasta"', 422);
        }

        //las condiciones son texto fijo y los valores van siempre como parámetros (como en BackofficeController)
        $condiciones = [];
        $parametros = [];
        if (isset(Evento::TIPOS[$tipo])) {
            $condiciones[] = 'e.tipo = ?';
            $parametros[] = $tipo;
        }
        if ($usuarioId !== null) {
            $condiciones[] = '(e.actor_id = ? OR e.usuario_id = ?)';
            array_push($parametros, $usuarioId, $usuarioId);
        }
        if ($reservaId !== null) {
            $condiciones[] = 'e.reserva_id = ?';
            $parametros[] = $reservaId;
        }
        if ($desde !== null) {
            $condiciones[] = 'e.creado_en >= ?';
            $parametros[] = $desde;
        }
        if ($hasta !== null) {
            $condiciones[] = 'e.creado_en < ?';
            $parametros[] = $hasta;
        }
        $where = $condiciones ? ' WHERE ' . implode(' AND ', $condiciones) : '';

        $pdo = Conexion::obtener();
        $consultaTotal = $pdo->prepare('SELECT COUNT(*) FROM eventos e' . $where);
        $consultaTotal->execute($parametros);
        $total = (int) $consultaTotal->fetchColumn();

        //la unidad sale del evento o, si no la tiene, de su reserva
        $consulta = $pdo->prepare(
            'SELECT e.id, e.creado_en, e.tipo, e.actor_id, e.actor_rol, e.usuario_id, e.reserva_id, e.detalle, e.request_id,
                    a.nombre AS actor_nombre, us.nombre AS usuario_nombre, us.mail AS usuario_mail,
                    un.id AS unidad_id, un.nombre AS unidad_nombre
             FROM eventos e
             LEFT JOIN usuarios a ON a.id = e.actor_id
             LEFT JOIN usuarios us ON us.id = e.usuario_id
             LEFT JOIN reservas r ON r.id = e.reserva_id
             LEFT JOIN unidades un ON un.id = COALESCE(e.unidad_id, r.unidad_id)'
            . $where .
            ' ORDER BY e.id DESC LIMIT ? OFFSET ?'
        );
        foreach ($parametros as $posicion => $valor) {
            $consulta->bindValue($posicion + 1, $valor);
        }
        $consulta->bindValue(count($parametros) + 1, self::POR_PAGINA, PDO::PARAM_INT);
        $consulta->bindValue(count($parametros) + 2, ($pagina - 1) * self::POR_PAGINA, PDO::PARAM_INT);
        $consulta->execute();

        Respuesta::json([
            'eventos'    => array_map([$this, 'formatear'], $consulta->fetchAll()),
            'pagina'     => $pagina,
            'por_pagina' => self::POR_PAGINA,
            'total'      => $total,
            'tipos'      => array_map(fn ($clave, $titulo) => ['tipo' => $clave, 'titulo' => $titulo], array_keys(Evento::TIPOS), Evento::TIPOS),
        ]);
    }

    //Un evento como lo muestra la pantalla
    private function formatear(array $fila): array
    {
        return [
            'id'         => (int) $fila['id'],
            'creado_en'  => str_replace(' ', 'T', $fila['creado_en']) . 'Z',//UTC: el front lo muestra en hora de Argentina
            'tipo'       => $fila['tipo'],
            'titulo'     => Evento::TIPOS[$fila['tipo']] ?? $fila['tipo'],
            //el que lo hizo; null si fue el sistema (un cron) o alguien sin sesión (actor_rol lo dice)
            'actor'      => $fila['actor_id'] === null ? null : [
                'id'     => (int) $fila['actor_id'],
                'nombre' => $fila['actor_nombre'],
                'rol'    => $fila['actor_rol'],
            ],
            'actor_rol'  => $fila['actor_rol'],
            'usuario'    => $fila['usuario_id'] === null ? null : [
                'id'     => (int) $fila['usuario_id'],
                'nombre' => $fila['usuario_nombre'],
                'mail'   => $fila['usuario_mail'],
            ],
            'reserva_id' => $fila['reserva_id'] === null ? null : (int) $fila['reserva_id'],
            'unidad'     => $fila['unidad_id'] === null ? null : ['id' => (int) $fila['unidad_id'], 'nombre' => $fila['unidad_nombre']],
            'detalle'    => $fila['detalle'] === null ? null : json_decode($fila['detalle'], true),
            'request_id' => $fila['request_id'],
        ];
    }

    //El comienzo del día AAAA-MM-DD de Argentina (más $diasDespues), en UTC como se guarda en la base.
    //null si no vino; false si no es una fecha válida.
    private function inicioDelDia(string $dia, int $diasDespues = 0): string|false|null
    {
        if ($dia === '') {
            return null;
        }
        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', $dia, new \DateTimeZone(self::ZONA_ARGENTINA));
        if ($fecha === false || $fecha->format('Y-m-d') !== $dia) {
            return false;
        }
        return $fecha->modify("+$diasDespues day")->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
