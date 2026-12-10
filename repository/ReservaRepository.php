<?php

namespace App\Repository;

use App\Log\Evento;
use App\Database\Conexion;
use App\Models\Reserva;
use App\Validacion\VencimientoReserva;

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

    //Las reservas del huésped para Mis reservas (todas, también las canceladas y expiradas), de la más nueva a la más
    //vieja, con su unidad, su estadía y su grupo. Las reservas de pago de un cambio de fechas no vienen sueltas.
    //Son filas para mostrar: una lista no aplica reglas, por eso no se arma como model.
    public static function paraMisReservas(int $huespedId): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                    r.monto_faltante, r.fecha_cobro, r.cancelada_por, r.motivo_cancelacion, r.excepcion,
                    r.extiende_reserva_id, r.cambio_de_reserva_id, r.importe_sin_descuento, r.porcentaje_descuento, r.no_show_en, r.huesped_id,
                    r.grupo_id, ug.titulo AS grupo_titulo,
                    e.ingreso_en, e.egreso_en,
                    u.id AS unidad_id, u.nombre AS unidad_nombre, u.hora_check_in, u.hora_check_out,
                    l.nombre AS localidad, l.provincia, f.url AS foto_principal
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN localidades l ON l.id = u.localidad_id
             LEFT JOIN fotos_unidad f ON f.unidad_id = u.id AND f.orden = 0
             LEFT JOIN estadias e ON e.reserva_id = r.id
             LEFT JOIN grupos_reserva g ON g.id = r.grupo_id
             LEFT JOIN unidades_grupales ug ON ug.id = g.grupal_id
             WHERE r.huesped_id = ? AND r.cambio_de_reserva_id IS NULL
             ORDER BY r.fecha_ingreso DESC, r.id DESC'
        );
        $consulta->execute([$huespedId]);
        return $consulta->fetchAll();
    }

    //La reserva del huésped con lo que hace falta para cancelarla (la política que aceptó, la unidad y su
    //propietario), o null si no existe o es de otro huésped
    public static function paraCancelar(int $id, int $huespedId): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.fecha_cobro, r.extiende_reserva_id,
                    r.retencion_mas_de_30, r.retencion_de_15_a_30, r.retencion_menos_de_15,
                    u.nombre AS unidad_nombre, p.id AS propietario_id, p.nombre AS propietario_nombre, p.mail AS propietario_mail
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios p ON p.id = u.propietario_id
             WHERE r.id = ? AND r.huesped_id = ?'
        );
        $consulta->execute([$id, $huespedId]);
        $reserva = $consulta->fetch();
        return $reserva === false ? null : $reserva;
    }

    //Las reservas en curso y próximas de una unidad (las que ocupan noches y terminan de $hoy en adelante), de la más
    //cercana a la más lejana, con el nombre del huésped
    public static function enCursoYProximasDeLaUnidad(int $unidadId, string $hoy): array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                    r.extiende_reserva_id, r.grupo_id, h.nombre AS huesped
             FROM reservas r
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.unidad_id = ? AND " . VencimientoReserva::ocupaNoches('r') . " AND r.fecha_egreso >= ?
               AND r.cambio_de_reserva_id IS NULL
             ORDER BY r.fecha_ingreso, r.id"
        );
        $consulta->execute([$unidadId, $hoy]);
        return $consulta->fetchAll();
    }

    //Las reservas de la unidad que canceló el huésped (o la plataforma) y los no-show de las últimas $horas horas,
    //de la más reciente a la más vieja, con si ya se liquidaron (para la excepción del propietario, #64)
    public static function canceladasRecientesDeLaUnidad(int $unidadId, int $horas): array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena,
                    r.cancelada_en, r.cancelada_por, r.no_show_en, r.excepcion, r.excepcion_en, h.nombre AS huesped,
                    EXISTS (SELECT 1 FROM liquidaciones q WHERE q.reserva_id = r.id) AS liquidada
             FROM reservas r
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.unidad_id = ? AND r.cambio_de_reserva_id IS NULL
               AND ((r.estado = 'cancelada' AND r.cancelada_por IN ('huesped', 'plataforma')
                     AND r.cancelada_en > UTC_TIMESTAMP() - INTERVAL $horas HOUR)
                 OR (r.estado = 'no_show' AND r.no_show_en > UTC_TIMESTAMP() - INTERVAL $horas HOUR))
             ORDER BY COALESCE(r.cancelada_en, r.no_show_en) DESC"
        );
        $consulta->execute([$unidadId]);
        return $consulta->fetchAll();
    }

    //Los nombres de las otras unidades de una reserva grupal, en el orden en que se reservaron
    public static function otrasUnidadesDelGrupo(int $grupoId, int $reservaId): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT u.nombre FROM reservas r JOIN unidades u ON u.id = r.unidad_id WHERE r.grupo_id = ? AND r.id <> ? ORDER BY r.id'
        );
        $consulta->execute([$grupoId, $reservaId]);
        return $consulta->fetchAll(\PDO::FETCH_COLUMN);
    }

    //Vence la seña de una reserva pendiente: las fechas quedan libres de nuevo.
    public static function marcarExpirada(int $id): void
    {
        $consulta = Conexion::obtener()->prepare("UPDATE reservas SET estado = 'expirada' WHERE id = ? AND estado = 'pendiente'");
        $consulta->execute([$id]);
        if ($consulta->rowCount() > 0) {
            Evento::registrar('reserva.expirada', ['reserva_id' => $id]);
        }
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

    // ---------- cancelaciones y excepciones (CancelacionService, ExcepcionService) ----------

    //La reserva con todo lo que hace falta para cancelarla con devolución: la política que aceptó, el saldo, la unidad,
    //el propietario y el huésped. $trabar: FOR UPDATE, dentro de una transacción. null si no existe.
    public static function paraCancelarConDevolucion(int $id, bool $trabar = false): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.fecha_cobro, r.monto_faltante, r.extiende_reserva_id, r.cambio_de_reserva_id,
                    r.retencion_mas_de_30, r.retencion_de_15_a_30, r.retencion_menos_de_15, r.huesped_id,
                    u.nombre AS unidad_nombre, p.id AS propietario_id, p.nombre AS propietario_nombre, p.mail AS propietario_mail,
                    h.nombre AS huesped_nombre, h.mail AS huesped_mail
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios p ON p.id = u.propietario_id
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.id = ?' . ($trabar ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$id]);
        $reserva = $consulta->fetch();
        return $reserva === false ? null : $reserva;
    }

    //La reserva de una unidad del propietario, con lo que hace falta para que él la cancele y avisarle al huésped,
    //o null si no existe o es de una unidad de otro
    public static function delPropietarioParaCancelar(int $id, int $propietarioId): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.bloqueo_expira_en, r.fecha_ingreso, r.fecha_egreso, r.huesped_id, r.extiende_reserva_id,
                    u.nombre AS unidad_nombre, h.nombre AS huesped_nombre, h.mail AS huesped_mail
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.id = ? AND u.propietario_id = ?'
        );
        $consulta->execute([$id, $propietarioId]);
        $reserva = $consulta->fetch();
        return $reserva === false ? null : $reserva;
    }

    //La reserva de una unidad del propietario con lo que hace falta para la excepción (cuándo y quién la canceló, la
    //excepción si ya la dio y si ya se liquidó), o null si no existe o es de otro. $trabar: FOR UPDATE.
    public static function paraExcepcion(int $id, int $propietarioId, bool $trabar = false): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT r.id, r.estado, r.fecha_ingreso, r.fecha_egreso, r.cancelada_en, r.cancelada_por, r.excepcion, r.excepcion_en,
                    r.no_show_en, r.huesped_id, u.nombre AS unidad_nombre, h.nombre AS huesped_nombre, h.mail AS huesped_mail,
                    EXISTS (SELECT 1 FROM liquidaciones q WHERE q.reserva_id = r.id) AS liquidada
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios h ON h.id = r.huesped_id
             WHERE r.id = ? AND u.propietario_id = ?' . ($trabar ? ' FOR UPDATE' : '')
        );
        $consulta->execute([$id, $propietarioId]);
        $reserva = $consulta->fetch();
        return $reserva === false ? null : $reserva;
    }

    //Deja la reserva cancelada con quién la canceló, cuándo (desde ahí corren las 48 hs de la excepción, #64) y,
    //si fue el propietario, por qué. $condicion: SQL extra para un UPDATE condicional (por ejemplo, que siga pendiente:
    //VencimientoReserva::pendienteVigente()). Devuelve cuántas filas cambió (0 si ya no cumplía la condición).
    public static function marcarCancelada(int $id, string $quien, ?string $motivo, string $ahora, string $condicion = '1 = 1'): int
    {
        $consulta = Conexion::obtener()->prepare(
            "UPDATE reservas SET estado = 'cancelada', cancelada_en = ?, cancelada_por = ?, motivo_cancelacion = ?
             WHERE id = ? AND $condicion"
        );
        $consulta->execute([$ahora, $quien, $motivo, $id]);
        return $consulta->rowCount();
    }

    //Anota la decisión del propietario sobre la excepción: $monto en pesos si le devuelve algo al huésped, o null si
    //decidió no devolver nada (queda solo el momento)
    public static function anotarExcepcion(int $id, ?string $monto, string $ahora): void
    {
        if ($monto === null) {
            Conexion::obtener()->prepare('UPDATE reservas SET excepcion_en = ? WHERE id = ?')->execute([$ahora, $id]);
            return;
        }
        Conexion::obtener()->prepare('UPDATE reservas SET excepcion = ?, excepcion_en = ? WHERE id = ?')->execute([$monto, $ahora, $id]);
    }
}
