<?php

namespace App\Log;

use App\Validacion\Notificaciones;
use App\Database\Conexion;

//Registro de eventos del negocio: quién hizo qué y cuándo (una reserva creada, una seña pagada, una cancelación
//automática por saldo vencido, una liquidación pagada, un inicio de sesión). Se guardan en la tabla eventos y los ve
//el backoffice en la pantalla "Actividad" (ActividadController).
//
//No es lo mismo que Log: Log es para nosotros (errores técnicos, en los logs de Railway, duran pocos días); Evento es
//la historia del negocio, en la base, y dura un año (la tarea diaria borra los más viejos: borrarViejos()).
//
//Quién lo hizo sale solo: el usuario de la sesión; 'sistema' si corre un cron (por consola); 'anonimo' si es una
//petición sin sesión (un inicio de sesión fallido).
//
//Nunca se guardan contraseñas, tokens, claves ni el DNI: en el detalle van solo datos chicos (montos, fechas, motivo).
//
//De cada evento salen también las notificaciones de la campanita (App\Validacion\Notificaciones): a quién le
//interesa y qué decirle. Se escriben en la misma transacción que el evento.
class Evento
{
    //Los tipos de evento y cómo se leen en la pantalla. Si se agrega uno, va acá (el filtro de la pantalla sale de esta lista).
    public const TIPOS = [
        'cuenta.creada'                       => 'Cuenta creada',
        'cuenta.inicio_sesion'                => 'Inició sesión',
        'cuenta.inicio_sesion_fallido'        => 'Inicio de sesión fallido',
        'cuenta.deshabilitada'                => 'Cuenta deshabilitada',
        'cuenta.reactivada'                   => 'Cuenta reactivada',
        'reserva.creada'                      => 'Reserva creada',
        'reserva.sena_pagada'                 => 'Seña pagada',
        'reserva.saldo_pagado'                => 'Saldo pagado',
        'reserva.pago_fallido'                => 'Pago fallido',
        'reserva.extension_pagada'            => 'Extensión pagada',
        'reserva.fechas_cambiadas'            => 'Fechas cambiadas',
        'reserva.expirada'                    => 'Venció sin pagar la seña',
        'reserva.cancelada'                   => 'Reserva cancelada',
        'reserva.cancelada_por_saldo_vencido' => 'Cancelada por saldo vencido',
        'reserva.no_show'                     => 'El huésped no se presentó',
        'reserva.finalizada_sola'             => 'Estadía cerrada sola (nadie registró el egreso)',
        'reserva.recordatorio_saldo'          => 'Recordatorio para pagar el saldo',
        'reserva.excepcion_dada'              => 'El propietario devolvió parte de lo retenido',
        'devolucion.enviada'                  => 'Devolución enviada',
        'devolucion.demorada'                 => 'Devolución demorada (se reintenta sola)',
        'devolucion.confirmada'               => 'Devolución confirmada',
        'liquidacion.generada'                => 'Liquidación generada',
        'liquidacion.pagada'                  => 'Liquidación pagada',
        'unidad.publicada'                    => 'Unidad publicada',
        'unidad.pausada'                      => 'Unidad pausada',
        'calendario.sincronizado'             => 'Calendario externo sincronizado',
    ];

    //Cuántos días se guardan los eventos (después los borra la tarea diaria)
    public const DIAS_QUE_SE_GUARDAN = 365;

    //Anota un evento. $sobre: a qué se refiere ('usuario_id', 'reserva_id', 'unidad_id', todos opcionales);
    //$detalle: datos chicos para mostrar (montos, fechas, motivo).
    //Si hay una transacción abierta, se escribe dentro de ella: si la operación se vuelve atrás, el evento también.
    //Después anota las notificaciones que salen de este evento (Notificaciones::porEvento).
    //Nunca lanza excepciones: si no se puede anotar, queda un aviso en los logs y la operación del usuario sigue.
    public static function registrar(string $tipo, array $sobre = [], array $detalle = []): void
    {
        $eventoId = null;
        $actorId = null;
        try {
            if (!isset(self::TIPOS[$tipo])) {//se anota igual, para no perderlo, pero avisa que falta en la lista
                Log::warning("Tipo de evento sin texto en Evento::TIPOS: $tipo");
            }
            [$actorId, $actorRol] = self::actor();
            Conexion::obtener()->prepare(
                'INSERT INTO eventos (creado_en, tipo, actor_id, actor_rol, usuario_id, reserva_id, unidad_id, detalle, request_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                gmdate('Y-m-d H:i:s'),
                $tipo,
                $actorId,
                $actorRol,
                $sobre['usuario_id'] ?? null,
                $sobre['reserva_id'] ?? null,
                $sobre['unidad_id'] ?? null,
                $detalle === [] ? null : json_encode($detalle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                PHP_SAPI === 'cli' ? null : Log::idPeticion(),//un cron no tiene petición
            ]);
            $eventoId = (int) Conexion::obtener()->lastInsertId();
        } catch (\Throwable $e) {
            Log::warning("No se pudo registrar el evento $tipo", $e, $sobre);
        }
        //aparte: si fallan las notificaciones, el evento queda igual
        try {
            Notificaciones::porEvento($tipo, $sobre, $detalle, $actorId, $eventoId);
        } catch (\Throwable $e) {
            Log::warning("No se pudieron anotar las notificaciones del evento $tipo", $e, $sobre);
        }
    }

    //Quién está haciendo la acción: [id, rol]. Por consola es el sistema (los crons); sin sesión, un anónimo.
    public static function actor(): array
    {
        if (PHP_SAPI === 'cli') {
            return [null, 'sistema'];
        }
        $usuario = $_SESSION['usuario'] ?? null;
        if ($usuario === null) {
            return [null, 'anonimo'];
        }
        return [(int) $usuario['id'], (string) $usuario['rol']];
    }

    //Borra los eventos de más de DIAS_QUE_SE_GUARDAN días (la tarea diaria) y devuelve cuántos borró
    public static function borrarViejos(): int
    {
        $consulta = Conexion::obtener()->prepare('DELETE FROM eventos WHERE creado_en < UTC_TIMESTAMP() - INTERVAL ? DAY');
        $consulta->execute([self::DIAS_QUE_SE_GUARDAN]);
        return $consulta->rowCount();
    }
}
