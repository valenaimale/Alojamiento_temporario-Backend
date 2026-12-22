<?php

namespace App\Validacion;

use App\Config\Config;

//Dónde se acumulan los contadores de los pedidos HTTP (cuántos hubo y cuánto tardaron) hasta que Grafana los lee.
//Con las sesiones en Redis (producción), en Redis: así las dos réplicas suman en el mismo lugar y /metricas devuelve
//el total, la atienda la réplica que la atienda. Sin Redis (desarrollo y tests), en un archivo de la carpeta temporal.
class AlmacenMetricas
{
    //La clave del hash de Redis y el nombre del archivo
    private const CLAVE = 'haylugar:metricas';

    //Suma $valores (['campo' => número, ...]) a los contadores. Un campo que no existe empieza en 0.
    public static function sumar(array $valores): void
    {
        $redis = self::redis();
        if ($redis !== null) {
            //todas las sumas en un solo viaje a Redis
            $redis->pipeline(function ($tuberia) use ($valores) {
                foreach ($valores as $campo => $valor) {
                    $tuberia->hincrbyfloat(self::CLAVE, $campo, $valor);
                }
            });
            return;
        }
        self::conArchivo(function (array $contadores) use ($valores): array {
            foreach ($valores as $campo => $valor) {
                $contadores[$campo] = ($contadores[$campo] ?? 0) + $valor;
            }
            return $contadores;
        });
    }

    //Todos los contadores: ['campo' => número, ...]
    public static function todos(): array
    {
        $redis = self::redis();
        if ($redis !== null) {
            return array_map('floatval', $redis->hgetall(self::CLAVE));
        }
        $contadores = [];
        self::conArchivo(function (array $actuales) use (&$contadores): array {
            $contadores = $actuales;
            return $actuales;
        });
        return $contadores;
    }

    //La conexión a Redis si las sesiones usan Redis (la misma configuración que bootstrap.php), o null
    private static function redis(): ?\Predis\Client
    {
        $driver = getenv('SESIONES_DRIVER') ?: Config::obtener('sesiones.driver');
        if ($driver !== 'redis') {
            return null;
        }
        $url = getenv('REDIS_URL') ?: '';
        return new \Predis\Client($url !== '' ? $url : [
            'host' => getenv('REDIS_HOST') ?: Config::obtener('sesiones.redis.host'),
            'port' => (int) (getenv('REDIS_PORT') ?: Config::obtener('sesiones.redis.port')),
        ]);
    }

    //Lee el archivo, le aplica $cambio y lo vuelve a escribir, con el archivo trabado (varios procesos a la vez)
    private static function conArchivo(callable $cambio): void
    {
        $archivo = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . str_replace(':', '-', self::CLAVE) . '.json', 'c+');
        if ($archivo === false) {
            return;
        }
        try {
            flock($archivo, LOCK_EX);
            $contadores = json_decode((string) stream_get_contents($archivo), true) ?: [];
            $nuevos = $cambio($contadores);
            ftruncate($archivo, 0);
            rewind($archivo);
            fwrite($archivo, json_encode($nuevos));
        } finally {
            flock($archivo, LOCK_UN);
            fclose($archivo);
        }
    }
}
