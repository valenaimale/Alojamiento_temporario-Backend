<?php

namespace App\Repository;

use App\Database\Conexion;
use App\Validacion\VencimientoReserva;

//El enlace iCal propio de cada unidad (tabla enlaces_calendario) y las noches que se publican en él.
class EnlaceCalendarioRepository
{
    //El token del enlace de la unidad, o null si todavía no lo creó
    public static function tokenDe(int $unidadId): ?string
    {
        $consulta = Conexion::obtener()->prepare('SELECT token FROM enlaces_calendario WHERE unidad_id = ?');
        $consulta->execute([$unidadId]);
        return $consulta->fetchColumn() ?: null;
    }

    //Guarda el token de la unidad. Si ya tenía uno, lo reemplaza: el enlace anterior deja de andar.
    public static function guardar(int $unidadId, string $token): void
    {
        Conexion::obtener()->prepare(
            'REPLACE INTO enlaces_calendario (unidad_id, token, creado_en) VALUES (?, ?, UTC_TIMESTAMP())'
        )->execute([$unidadId, $token]);
    }

    //La unidad de ese token (['id', 'nombre']), o null si el enlace no existe o se cambió
    public static function unidadDe(string $token): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT u.id, u.nombre FROM enlaces_calendario e JOIN unidades u ON u.id = e.unidad_id WHERE e.token = ?'
        );
        $consulta->execute([$token]);
        return $consulta->fetch() ?: null;
    }

    //Las reservas que ocupan noches desde $hoy, con la misma regla que usa la búsqueda: [['id', 'desde', 'salida'], ...]
    public static function reservasDesde(int $unidadId, string $hoy): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT id, fecha_ingreso AS desde, fecha_egreso AS salida FROM reservas
             WHERE unidad_id = ? AND ' . VencimientoReserva::ocupaNoches() . ' AND fecha_egreso > ?
             ORDER BY fecha_ingreso, id'
        );
        $consulta->execute([$unidadId, $hoy]);
        return $consulta->fetchAll();
    }

    //Los bloqueos cargados A MANO desde $hoy. Los que vinieron de otro calendario no se publican (ver el service).
    //En la base la última noche va incluida; la salida es el día siguiente.
    public static function bloqueosPropiosDesde(int $unidadId, string $hoy): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT id, fecha_desde AS desde, DATE_ADD(fecha_hasta, INTERVAL 1 DAY) AS salida FROM bloqueos_calendario
             WHERE unidad_id = ? AND calendario_id IS NULL AND fecha_hasta >= ?
             ORDER BY fecha_desde, id'
        );
        $consulta->execute([$unidadId, $hoy]);
        return $consulta->fetchAll();
    }
}
