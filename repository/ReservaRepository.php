<?php

namespace App\Repository;

use App\Database\Conexion;
use App\Models\Reserva;

//Las consultas sobre reservas: buscarlas y sus transiciones de estado, compartidas entre el pago de una reserva común
//y el de una grupal.
class ReservaRepository
{
    //La reserva del huésped, con los datos de su unidad, o null si no existe o es de otro huésped (la de otro "no
    //existe": así nadie averigua reservas ajenas probando números).
    //$trabar: FOR UPDATE, hasta el fin de la transacción ya abierta (Conexion::enTransaccion).
    public static function delHuesped(int $id, int $huespedId, bool $trabar = false): ?Reserva
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.extiende_reserva_id, r.cambio_de_reserva_id, r.importe_sena, r.monto_faltante, r.fecha_cobro, r.retencion_menos_de_15,
                    r.fecha_ingreso, r.fecha_egreso, r.grupo_id, u.nombre AS unidad_nombre, u.hora_check_in, u.hora_check_out
             FROM reservas r JOIN unidades u ON u.id = r.unidad_id
             WHERE r.id = ? AND r.huesped_id = ?' . ($trabar ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$id, $huespedId]);
        $fila = $consulta->fetch();
        return $fila === false ? null : Reserva::desdeFila($fila);
    }

    //Vence la seña de una reserva pendiente: las fechas quedan libres de nuevo.
    public static function marcarExpirada(int $id): void
    {
        Conexion::obtener()->prepare("UPDATE reservas SET estado = 'expirada' WHERE id = ? AND estado = 'pendiente'")->execute([$id]);
    }

    //Confirma la reserva: se pagó la seña.
    public static function confirmar(int $id): void
    {
        Conexion::obtener()->prepare("UPDATE reservas SET estado = 'confirmada' WHERE id = ?")->execute([$id]);
    }

    //Deja la reserva sin nada que pagar: se pagó el saldo.
    public static function limpiarSaldo(int $id): void
    {
        Conexion::obtener()->prepare('UPDATE reservas SET monto_faltante = 0 WHERE id = ?')->execute([$id]);
    }
}
