<?php

namespace App\Repository;

use App\Database\Conexion;

//Consultas sobre la tabla unidades, compartidas entre varios controllers.
class UnidadRepository
{
    //Traba la fila de la unidad hasta el commit: dos operaciones a la vez sobre la misma unidad no pueden pisarse.
    //Hay que llamarla dentro de una transacción ya abierta ($pdo->beginTransaction()); si no, el lock se libera enseguida.
    public static function lockPorId(int $id): void
    {
        Conexion::obtener()->prepare('SELECT id FROM unidades WHERE id = ? FOR UPDATE')->execute([$id]);
    }

    //La unidad publicada que se va a reservar, con lo que se copia a la reserva (seña y política), o null si no
    //existe o no está publicada. La traba hasta el commit (FOR UPDATE): si dos huéspedes reservan las mismas fechas a
    //la vez, el segundo espera al primero y recién ahí mira las noches ocupadas, así nunca hay dos reservas
    //superpuestas. Tiene que ser la primera lectura de la transacción: las siguientes ya ven lo que guardó el primero.
    public static function trabarParaReservar(int $id): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT id, propietario_id, nombre, capacidad, disponible, porcentaje_sena,
                    retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15
             FROM unidades WHERE id = ? AND estado_publicacion = 'publicada'
             FOR UPDATE"
        );
        $consulta->execute([$id]);
        $unidad = $consulta->fetch();
        return $unidad === false ? null : $unidad;
    }
}
