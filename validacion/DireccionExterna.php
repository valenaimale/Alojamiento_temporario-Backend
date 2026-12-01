<?php

namespace App\Validacion;

//A dónde puede salir el servidor cuando baja algo que escribió un usuario (el calendario iCal de una unidad,
//US3.5). Sin esto, cualquiera con cuenta de propietario podría hacer que NUESTRO servidor pida direcciones de la
//red interna (la base, Redis, *.railway.internal) y enterarse de lo que hay ahí por el error que le mostramos.
//Es lo que se conoce como SSRF.
//
//No alcanza con mirar el texto de la dirección: un dominio puede resolver a una IP interna, y un servidor público
//puede contestar una redirección hacia adentro. Por eso acá se hacen tres cosas:
//  1. se resuelve el dominio ANTES de salir y se controla la IP;
//  2. esa IP se le fija a curl (CURLOPT_RESOLVE), así no puede cambiar entre el control y la conexión;
//  3. las redirecciones no las sigue curl sola: cada salto vuelve a pasar por lo mismo.
//
//No toca la base. El resolver de nombres se puede reemplazar ($resolver), así se prueba sin DNS ni red.
class DireccionExterna
{
    //Cuántas redirecciones se siguen antes de darse por vencido
    public const MAXIMOS_SALTOS = 3;

    //Una IP a la que el servidor puede salir: las privadas y las reservadas quedan afuera. Cubre 127.0.0.0/8,
    //10/8, 172.16/12, 192.168/16, 169.254/16 (metadatos de la nube), 0.0.0.0/8, ::1, fc00::/7 (Railway) y las
    //IPv6 que envuelven una IPv4 (::ffff:127.0.0.1).
    public static function ipPublica(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    //La dirección, lista para pedirla: ['url', 'host', 'puerto', 'ip'].
    //Lanza una excepción con un mensaje que el propietario pueda entender si no se puede salir ahí.
    //$resolver: host => lista de IPs. Por defecto, el DNS del sistema.
    public static function resolver(string $url, ?callable $resolver = null): array
    {
        $partes = parse_url($url);
        $esquema = strtolower($partes['scheme'] ?? '');
        $host = $partes['host'] ?? '';
        if ($partes === false || !in_array($esquema, ['http', 'https'], true) || $host === '') {
            throw new \RuntimeException('El enlace tiene que ser una dirección http o https');
        }

        $puerto = (int) ($partes['port'] ?? ($esquema === 'https' ? 443 : 80));
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]                                   //ya es una IP: no hay nada que resolver
            : ($resolver ?? [self::class, 'ipsDe'])($host);

        if ($ips === []) {
            throw new \RuntimeException("No pudimos encontrar el servidor $host");
        }
        //si CUALQUIERA de sus IPs es interna, no se sale: un dominio puede contestar distinto en cada consulta
        foreach ($ips as $ip) {
            if (!self::ipPublica($ip)) {
                throw new \RuntimeException("$host apunta a una dirección interna: el calendario tiene que estar en internet");
            }
        }

        return ['url' => $url, 'host' => $host, 'puerto' => $puerto, 'ip' => $ips[0]];
    }

    //La dirección a la que lleva una redirección, que puede venir entera ("https://…") o relativa ("/cal.ics").
    //Se arma contra la anterior, como hace el navegador.
    public static function absoluta(string $anterior, string $ubicacion): string
    {
        $ubicacion = trim($ubicacion);
        if (preg_match('#^https?://#i', $ubicacion) === 1) {
            return $ubicacion;
        }
        $partes = parse_url($anterior);
        $base = strtolower($partes['scheme'] ?? 'https') . '://' . ($partes['host'] ?? '')
            . (isset($partes['port']) ? ':' . $partes['port'] : '');
        if (str_starts_with($ubicacion, '/')) {
            return $base . $ubicacion;
        }
        $ruta = $partes['path'] ?? '/';
        $corte = strrpos($ruta, '/');//la carpeta de la dirección anterior: /v1/export → /v1/
        return $base . ($corte === false ? '/' : substr($ruta, 0, $corte + 1)) . $ubicacion;
    }

    //Las IPs de un dominio, v4 y v6. Devuelve [] si no resuelve.
    private static function ipsDe(string $host): array
    {
        $registros = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];
        foreach ($registros as $registro) {
            $ip = $registro['ip'] ?? $registro['ipv6'] ?? null;
            if ($ip !== null) {
                $ips[] = $ip;
            }
        }
        if ($ips === []) {//algunos entornos no dejan consultar los registros: queda el resolver común
            $ips = @gethostbynamel($host) ?: [];
        }
        return $ips;
    }
}
