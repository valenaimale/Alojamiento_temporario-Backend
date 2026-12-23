<?php

namespace App\Validacion;

use App\Database\Conexion;

//Las notificaciones de la campanita. Salen de los eventos del negocio (App\Log\Evento::registrar las pide para cada
//evento): acá está a quién le interesa cada evento y qué decirle.
//
//Reglas:
//  - a quien hizo la acción no se le avisa (ya lo vio en pantalla): si el huésped cancela, le llega al propietario;
//    si la cancela el sistema por saldo vencido, les llega a los dos. Excepción: al huésped le llegan siempre su
//    cancelación y sus devoluciones (SIEMPRE_AL_HUESPED), porque son plata suya y le sirve tenerlo anotado, igual que el mail;
//  - se escriben en la misma transacción que el evento: si la operación se vuelve atrás, no queda ningún aviso;
//  - el texto se arma ahora y se guarda hecho, así el aviso dice lo que pasó aunque la reserva cambie después.
//Los mails siguen saliendo como siempre: la campanita es lo mismo, adentro de la app.
class Notificaciones
{
    //Cuántos días se guardan las leídas (la tarea diaria las borra después); las no leídas, un año
    public const DIAS_LEIDAS = 90;
    public const DIAS_SIN_LEER = 365;

    //Cómo se nombra a quien canceló
    private const POR = ['huesped' => 'el huésped', 'propietario' => 'el propietario', 'plataforma' => 'la plataforma'];

    //Los eventos que le llegan al huésped aunque los haya provocado él (su cancelación hace salir la devolución en su
    //misma petición): sin esto, la campanita no decía nada de la plata que se le devolvió
    private const SIEMPRE_AL_HUESPED = ['reserva.cancelada', 'devolucion.confirmada'];

    //Anota las notificaciones del evento $tipo. $sobre y $detalle son los del evento; $actorId, quien lo hizo
    //(null: el sistema o alguien sin sesión). Si el evento no le interesa a nadie, no hace nada.
    public static function porEvento(string $tipo, array $sobre, array $detalle, ?int $actorId, ?int $eventoId): void
    {
        $reservaId = $sobre['reserva_id'] ?? null;
        $unidadId = $sobre['unidad_id'] ?? null;
        if ($reservaId === null && $unidadId === null) {
            return;//las de cuentas no avisan nada
        }
        $datos = self::datos($reservaId, $unidadId);
        if ($datos === null) {
            return;
        }
        $insertar = Conexion::obtener()->prepare(
            'INSERT INTO notificaciones (usuario_id, creada_en, titulo, mensaje, enlace, reserva_id, evento_id) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $avisados = [];
        foreach (self::avisos($tipo, $detalle, $datos) as [$destinatario, $titulo, $mensaje]) {
            $usuarioId = $datos[$destinatario . '_id'];
            //sin destinatario (una unidad sin administrador), el que hizo la acción, o alguien ya avisado (un propietario
            //que también es el huésped de su propia unidad)
            $suyo = $usuarioId === $actorId && !($destinatario === 'huesped' && in_array($tipo, self::SIEMPRE_AL_HUESPED, true));
            if ($usuarioId === null || $suyo || isset($avisados[$usuarioId])) {
                continue;
            }
            $avisados[$usuarioId] = true;
            $insertar->execute([
                $usuarioId, gmdate('Y-m-d H:i:s'), $titulo, $mensaje,
                self::enlace($tipo, $destinatario, $datos), $reservaId, $eventoId,
            ]);
        }
    }

    //Qué avisarle a quién por cada evento: [[destinatario (huesped, propietario o administrador), título, mensaje], ...]
    public static function avisos(string $tipo, array $detalle, array $datos): array
    {
        $unidad = $datos['unidad'];
        $fechas = $datos['ingreso'] === null ? '' : 'Del ' . self::dia($datos['ingreso']) . ' al ' . self::dia($datos['egreso']) . '.';
        $alDuenio = fn (string $titulo, string $mensaje) => [['propietario', $titulo, $mensaje], ['administrador', $titulo, $mensaje]];

        switch ($tipo) {
            case 'reserva.sena_pagada':
                return $alDuenio("Nueva reserva en $unidad", "$fechas El huésped ya pagó la seña.");
            case 'reserva.saldo_pagado':
                return $alDuenio("Pagaron el saldo de una reserva en $unidad", "$fechas La reserva quedó paga.");
            case 'reserva.extension_pagada':
                return $alDuenio("Extendieron una estadía en $unidad", 'El huésped pagó noches adicionales a continuación de su reserva.');
            case 'reserva.fechas_cambiadas':
                return $alDuenio("Cambiaron las fechas de una reserva en $unidad", "Ahora es: " . lcfirst($fechas));
            case 'reserva.cancelada':
                $por = self::POR[$detalle['por'] ?? ''] ?? 'alguien';
                $motivo = isset($detalle['motivo']) ? " Motivo: {$detalle['motivo']}." : '';
                //si canceló él mismo, se le habla en primera persona y se le dice cuánto se retiene según la política
                $alHuesped = ($detalle['por'] ?? '') === 'huesped'
                    ? ["Cancelaste tu reserva en $unidad", "$fechas" . self::retencion($detalle) . self::devolucion($detalle)]
                    : ["Se canceló tu reserva en $unidad", "$fechas La canceló $por.$motivo" . self::devolucion($detalle)];
                return [
                    ['huesped', ...$alHuesped],
                    ...$alDuenio("Se canceló una reserva en $unidad", "$fechas La canceló $por. Esas noches quedaron libres."),
                ];
            case 'reserva.cancelada_por_saldo_vencido':
                return [
                    ['huesped', "Cancelamos tu reserva en $unidad", "$fechas No se pagó el saldo a tiempo." . self::devolucion($detalle)],
                    ...$alDuenio("Se canceló una reserva en $unidad por saldo impago", "$fechas Esas noches quedaron libres."),
                ];
            case 'reserva.expirada':
                return [['huesped', "Venció tu reserva en $unidad", "$fechas No se pagó la seña a tiempo y esas noches quedaron libres."]];
            case 'reserva.no_show':
                return [
                    ['huesped', "Registramos que no llegaste a $unidad", "$fechas La reserva quedó como no presentada."],
                    ...$alDuenio("El huésped no se presentó en $unidad", "$fechas La reserva quedó como no presentada."),
                ];
            case 'reserva.recordatorio_saldo':
                //en una grupal nombra todas las unidades; el mismo día del límite, avisa que es el último
                $dondeSaldo = $detalle['unidades'] ?? $unidad;
                $seCancela = empty($detalle['grupal']) ? 'la reserva se cancela sola' : 'se cancelan solas todas las unidades';
                if (!empty($detalle['vence_hoy'])) {
                    return [['huesped', "Hoy es el último día para pagar el saldo de tu reserva en $dondeSaldo",
                        'Pagá ' . self::pesos($detalle['debe']) . ' antes de que termine el día. Si no, mañana ' . $seCancela . '.']];
                }
                return [['huesped', "Pagá el saldo de tu reserva en $dondeSaldo",
                    'Tenés hasta el ' . self::dia($detalle['limite']) . ' para pagar ' . self::pesos($detalle['debe']) . '. Si no, ' . $seCancela . '.']];
            case 'devolucion.confirmada':
                $monto = isset($detalle['monto_pesos']) ? self::pesos($detalle['monto_pesos']) : 'la devolución';
                return [['huesped', "Te devolvimos $monto", "La devolución de tu reserva cancelada en $unidad ya está en tu billetera."]];
            case 'reserva.excepcion_dada':
                //el propietario devuelve algo más de lo retenido (#64): se dice el total, no solo lo de la excepción
                return [['huesped', 'El propietario te devuelve ' . self::pesos($detalle['excepcion']) . " más por $unidad",
                    self::totalDevuelto($detalle) . ' Lo del propietario te llega a tu billetera en los próximos minutos.']];
            case 'devolucion.demorada':
                return [['huesped', 'Tu devolución está demorada', "La red no respondió al devolverte la plata de $unidad: la reintentamos sola en unos minutos."]];
            case 'liquidacion.generada':
                return [['propietario', "Liquidación lista de $unidad",
                    "$fechas Te corresponden " . self::pesos($detalle['importe_propietario'] ?? '0') . '.']];
            case 'liquidacion.pagada':
                //si tenía una excepción del propietario, esa plata le llega al huésped en esta misma transacción
                $excepcion = (string) ($detalle['excepcion'] ?? '0');
                $alHuesped = bccomp($excepcion, '0', 2) > 0
                    ? [['huesped', 'Te devolvimos ' . self::pesos($excepcion) . ' más', "Lo que te devolvió el propietario de $unidad ya está en tu billetera."]]
                    : [];
                return [
                    ...$alHuesped,
                    ['propietario', "Te pagamos la liquidación de $unidad", "$fechas Ya está en tu billetera."],
                    ['administrador', "Te pagamos la comisión de $unidad", "$fechas Ya está en tu billetera."],
                ];
            case 'calendario.sincronizado':
                if (($detalle['conflictos'] ?? 0) === 0) {
                    return [];
                }
                return [['propietario', "Conflicto con {$detalle['calendario']} en $unidad",
                    "Hay {$detalle['conflictos']} noches ocupadas en {$detalle['calendario']} que también tienen una reserva en la app. Revisalas."]];
            default:
                return [];
        }
    }

    //A qué pantalla del front lleva el aviso (desde vistas/): el huésped a sus reservas; el propietario y el
    //administrador a las reservas de la unidad, o a sus liquidaciones si es una liquidación
    private static function enlace(string $tipo, string $destinatario, array $datos): string
    {
        if ($destinatario === 'huesped') {
            return 'reservas/mis-reservas.html';
        }
        if (str_starts_with($tipo, 'liquidacion.')) {
            return $destinatario === 'propietario' ? 'liquidaciones/mis-liquidaciones.html' : 'liquidaciones/comisiones.html';
        }
        return 'unidades/disponibilidad-unidad.html?id=' . $datos['unidad_id'];
    }

    //Los involucrados de la reserva (o de la unidad, si el evento no tiene reserva), o null si no existe
    private static function datos(?int $reservaId, ?int $unidadId): ?array
    {
        $pdo = Conexion::obtener();
        if ($reservaId !== null) {
            $consulta = $pdo->prepare(
                'SELECT r.huesped_id, u.id AS unidad_id, u.nombre AS unidad, u.propietario_id, a.administrador_id,
                        r.fecha_ingreso AS ingreso, r.fecha_egreso AS egreso
                 FROM reservas r
                 JOIN unidades u ON u.id = r.unidad_id
                 LEFT JOIN administraciones a ON a.unidad_id = u.id
                 WHERE r.id = ? LIMIT 1'
            );
            $consulta->execute([$reservaId]);
        } else {
            $consulta = $pdo->prepare(
                'SELECT NULL AS huesped_id, u.id AS unidad_id, u.nombre AS unidad, u.propietario_id, a.administrador_id,
                        NULL AS ingreso, NULL AS egreso
                 FROM unidades u
                 LEFT JOIN administraciones a ON a.unidad_id = u.id
                 WHERE u.id = ? LIMIT 1'
            );
            $consulta->execute([$unidadId]);
        }
        $fila = $consulta->fetch();
        if ($fila === false) {
            return null;
        }
        foreach (['huesped_id', 'unidad_id', 'propietario_id', 'administrador_id'] as $clave) {
            $fila[$clave] = $fila[$clave] === null ? null : (int) $fila[$clave];
        }
        return $fila;
    }

    //" Te devolvemos $ 12.600,00." si hay devolución; si no, nada
    private static function devolucion(array $detalle): string
    {
        $monto = $detalle['devolucion'] ?? '0';
        return bccomp((string) $monto, '0', 2) > 0 ? ' Te devolvemos ' . self::pesos((string) $monto) . '.' : '';
    }

    //" Según la política de cancelación se retienen $ 2.000,00." si se retuvo algo; si no, nada
    private static function retencion(array $detalle): string
    {
        $monto = (string) ($detalle['retencion'] ?? '0');
        return bccomp($monto, '0', 2) > 0 ? ' Según la política de cancelación se retienen ' . self::pesos($monto) . '.' : '';
    }

    //"En total te devolvemos $ 9.000,00: $ 8.000,00 al cancelar y $ 1.000,00 del propietario." (o solo lo del
    //propietario, si al cancelar no se devolvió nada: un no-show o una política que retiene todo)
    public static function totalDevuelto(array $detalle): string
    {
        $excepcion = (string) $detalle['excepcion'];
        $antes = (string) ($detalle['devuelto_antes'] ?? '0');
        if (bccomp($antes, '0', 2) <= 0) {
            return 'En total te devolvemos ' . self::pesos($excepcion) . ', que decidió devolverte el propietario de lo retenido.';
        }
        return 'En total te devolvemos ' . self::pesos(bcadd($antes, $excepcion, 2)) . ': ' . self::pesos($antes)
            . ' que ya te devolvimos al cancelar y ' . self::pesos($excepcion) . ' que decidió devolverte el propietario de lo retenido.';
    }

    //"2026-12-05" → "05/12/2026"
    private static function dia(string $fecha): string
    {
        return implode('/', array_reverse(explode('-', substr($fecha, 0, 10))));
    }

    //"12600.5" → "$ 12.600,50"
    private static function pesos(string $monto): string
    {
        return '$ ' . number_format((float) $monto, 2, ',', '.');
    }

    //Borra las leídas de más de DIAS_LEIDAS días y todas las de más de DIAS_SIN_LEER (la tarea diaria).
    //Devuelve cuántas borró.
    public static function borrarViejas(): int
    {
        $consulta = Conexion::obtener()->prepare(
            'DELETE FROM notificaciones
             WHERE (leida_en IS NOT NULL AND creada_en < UTC_TIMESTAMP() - INTERVAL ? DAY)
                OR creada_en < UTC_TIMESTAMP() - INTERVAL ? DAY'
        );
        $consulta->execute([self::DIAS_LEIDAS, self::DIAS_SIN_LEER]);
        return $consulta->rowCount();
    }
}
