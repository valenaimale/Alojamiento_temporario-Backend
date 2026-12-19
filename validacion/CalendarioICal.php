<?php

namespace App\Validacion;

//Los calendarios que Booking y Airbnb publican en iCal (US3.5, RF-16): qué noches están ocupadas allá, para
//bloquearlas acá y no vender dos veces la misma noche.
//
//Se lee solo lo que hace falta de cada VEVENT: el UID (para reconocer el mismo evento en la próxima
//sincronización) y las fechas. No se interpretan repeticiones (RRULE): ni Booking ni Airbnb las usan para las
//reservas, y adivinar mal bloquearía noches que están libres.
//
//Lo importante de iCal: DTEND es EXCLUSIVO. Un evento del 10 al 15 ocupa las noches del 10 al 14, que es
//exactamente cómo guardamos un bloqueo (fecha_desde y fecha_hasta son noches, las dos incluidas).
//
//No toca la base ni la red: recibe el texto del calendario, así que se prueba con tests unitarios.
class CalendarioICal
{
    //Un calendario con más eventos que esto viene de otra cosa (un calendario personal, por ejemplo): se corta,
    //para no llenarle la agenda al propietario con miles de bloqueos.
    public const MAXIMO_EVENTOS = 500;

    //Los eventos de un calendario, como noches ocupadas: [['uid', 'desde', 'hasta', 'resumen'], ...], ordenados
    //por fecha. 'desde' es la primera noche y 'hasta' la última, las dos incluidas.
    //Se saltean los eventos cancelados, los que no traen fechas y los que no ocupan ninguna noche (un evento de
    //un día suelto, con DTEND el mismo día o el siguiente, no es una estadía).
    public static function eventos(string $texto): array
    {
        $eventos = [];
        foreach (self::bloques(self::desdoblar($texto)) as $bloque) {
            $evento = self::evento($bloque);
            if ($evento !== null) {
                $eventos[] = $evento;
            }
            if (count($eventos) >= self::MAXIMO_EVENTOS) {
                break;
            }
        }

        usort($eventos, fn (array $a, array $b) => [$a['desde'], $a['uid']] <=> [$b['desde'], $b['uid']]);
        return $eventos;
    }

    //Qué cambió entre lo que ya está bloqueado por este calendario y lo que dice ahora.
    //$existentes: [['id', 'uid_externo', 'fecha_desde', 'fecha_hasta'], ...], como están en la base.
    //Devuelve ['altas' => eventos a bloquear, 'bajas' => ids de bloqueos a borrar].
    //
    //Un evento que no cambió no se toca: así la sincronización se puede correr cada 10 minutos sin reescribir
    //la agenda entera. Si un evento cambió de fechas, se borra el bloqueo viejo y se crea el nuevo: moverlo
    //sería lo mismo y hace falta volver a controlar que no pise nada.
    public static function cambios(array $existentes, array $eventos): array
    {
        $porUid = [];
        foreach ($existentes as $bloqueo) {
            $porUid[(string) $bloqueo['uid_externo']] = $bloqueo;
        }

        $altas = [];
        $siguen = [];
        foreach ($eventos as $evento) {
            $bloqueo = $porUid[$evento['uid']] ?? null;
            if ($bloqueo !== null && $bloqueo['fecha_desde'] === $evento['desde'] && $bloqueo['fecha_hasta'] === $evento['hasta']) {
                $siguen[(int) $bloqueo['id']] = true;//el mismo evento con las mismas noches: queda como está
                continue;
            }
            $altas[] = $evento;
        }

        $bajas = [];
        foreach ($existentes as $bloqueo) {
            if (!isset($siguen[(int) $bloqueo['id']])) {
                $bajas[] = (int) $bloqueo['id'];//ya no está en el calendario, o cambió de fechas
            }
        }

        return ['altas' => $altas, 'bajas' => $bajas];
    }

    //Arma un calendario iCal con noches ocupadas, para que lo lea otra plataforma. $eventos: [['uid', 'desde',
    //'salida', 'resumen'], ...] con fechas AAAA-MM-DD; 'salida' es el día del egreso, que es justo lo que va en DTEND
    //(exclusivo). $ahora: el momento en UTC (DTSTAMP, obligatorio). Las líneas terminan en CRLF, como pide el RFC 5545.
    public static function armar(array $eventos, string $ahora): string
    {
        $lineas = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//HayLugar//Calendario//ES', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        foreach ($eventos as $evento) {
            array_push(
                $lineas,
                'BEGIN:VEVENT',
                'UID:' . $evento['uid'],
                'DTSTAMP:' . $ahora,
                'DTSTART;VALUE=DATE:' . str_replace('-', '', $evento['desde']),
                'DTEND;VALUE=DATE:' . str_replace('-', '', $evento['salida']),
                'SUMMARY:' . $evento['resumen'],
                'END:VEVENT'
            );
        }
        $lineas[] = 'END:VCALENDAR';
        return implode("\r\n", $lineas) . "\r\n";
    }

    //Las líneas plegadas de iCal vuelven a ser una sola: una línea que sigue empieza con un espacio o un tabulador
    //(RFC 5545). Si no se desdobla, una URL larga o un resumen cortado se leen partidos.
    private static function desdoblar(string $texto): string
    {
        return preg_replace("/\r?\n[ \t]/", '', str_replace("\r\n", "\n", $texto)) ?? '';
    }

    //Los VEVENT del calendario, cada uno como su lista de líneas
    private static function bloques(string $texto): array
    {
        $bloques = [];
        $actual = null;
        foreach (explode("\n", $texto) as $linea) {
            $linea = trim($linea);
            if (strcasecmp($linea, 'BEGIN:VEVENT') === 0) {
                $actual = [];
                continue;
            }
            if (strcasecmp($linea, 'END:VEVENT') === 0) {
                if ($actual !== null) {
                    $bloques[] = $actual;
                }
                $actual = null;
                continue;
            }
            if ($actual !== null && $linea !== '') {
                $actual[] = $linea;
            }
        }
        return $bloques;
    }

    //Un VEVENT como noches ocupadas, o null si no se puede usar
    private static function evento(array $lineas): ?array
    {
        $propiedades = [];
        foreach ($lineas as $linea) {
            $dosPuntos = strpos($linea, ':');
            if ($dosPuntos === false) {
                continue;
            }
            $nombre = strtoupper(explode(';', substr($linea, 0, $dosPuntos))[0]);//DTSTART;VALUE=DATE → DTSTART
            $propiedades[$nombre] ??= trim(substr($linea, $dosPuntos + 1));
        }

        if (strcasecmp($propiedades['STATUS'] ?? '', 'CANCELLED') === 0) {
            return null;//la reserva de allá se canceló: esas noches no se bloquean
        }

        $desde = self::fecha($propiedades['DTSTART'] ?? '');
        $hasta = self::fecha($propiedades['DTEND'] ?? '');
        if ($desde === null || $hasta === null) {
            return null;
        }

        //DTEND es exclusivo: la última noche es el día anterior a la salida
        $ultimaNoche = $hasta->modify('-1 day');
        if ($ultimaNoche < $desde) {
            return null;//no ocupa ninguna noche
        }

        $resumen = $propiedades['SUMMARY'] ?? '';
        return [
            //sin UID se usa uno armado con las fechas: no es tan estable, pero evita duplicar el mismo evento
            'uid'     => ($propiedades['UID'] ?? '') !== ''
                ? mb_substr($propiedades['UID'], 0, 255)
                : 'sin-uid-' . $desde->format('Ymd') . '-' . $ultimaNoche->format('Ymd'),
            'desde'   => $desde->format('Y-m-d'),
            'hasta'   => $ultimaNoche->format('Y-m-d'),
            'resumen' => mb_substr($resumen, 0, 255),
        ];
    }

    //"20270310", "20270310T140000Z" o "20270310T110000" → la fecha; null si no se entiende.
    //De las que traen hora se usa el día tal cual viene: una reserva de Booking o Airbnb es por noches, y
    //convertir husos horarios movería el bloqueo un día entero.
    private static function fecha(string $valor): ?\DateTimeImmutable
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $valor, $partes) !== 1) {
            return null;
        }
        return ValidadorFechas::fecha("$partes[1]-$partes[2]-$partes[3]");
    }
}
