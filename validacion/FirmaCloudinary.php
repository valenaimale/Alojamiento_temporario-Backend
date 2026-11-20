<?php

namespace App\Validacion;

use App\Config\Config;
use App\Log\Log;

//Subidas firmadas a Cloudinary (plan de la entrega del 28/11). Antes el navegador subía con un preset sin firma: cualquiera
//que leyera el JS podía subir imágenes a nuestra cuenta, y una foto quitada no se podía borrar.
//Ahora el back firma cada subida (POST /unidades/fotos/firma), solo para quien maneja la unidad, y la imagen queda en la
//carpeta de esa unidad ("unidades/5"). Al agregar la foto se exige esa carpeta: una firma de una unidad no sirve para otra.
//Con la clave de la API también se puede borrar de Cloudinary la foto que se quita.
//
//La firma es la de Cloudinary: sha1 de los parámetros ordenados por nombre, "clave=valor" unidos con "&", seguido del secreto
//(https://cloudinary.com/documentation/authentication_signatures). El secreto nunca sale del back.
//Configuración: CLOUDINARY_CUENTA, CLOUDINARY_API_KEY y CLOUDINARY_API_SECRET (variables de Railway, nunca en el repo).
class FirmaCloudinary
{
    //Cuánto dura una firma para Cloudinary: rechaza las de más de una hora
    public const VALIDEZ_SEGUNDOS = 3600;

    //La carpeta de Cloudinary de las fotos de una unidad
    public static function carpeta(int $unidadId): string
    {
        return "unidades/$unidadId";
    }

    //La firma de Cloudinary para esos parámetros. Sin base ni red, para probarla sola.
    //No entran en la firma file, cloud_name, resource_type ni api_key (así lo define Cloudinary).
    public static function firmar(array $parametros, string $secreto): string
    {
        unset($parametros['file'], $parametros['cloud_name'], $parametros['resource_type'], $parametros['api_key']);
        ksort($parametros);
        $pares = [];
        foreach ($parametros as $clave => $valor) {
            $pares[] = "$clave=$valor";
        }
        return sha1(implode('&', $pares) . $secreto);
    }

    //Si están la clave y el secreto de la API: sin ellos no se puede firmar
    public static function configurada(): bool
    {
        return Config::obtener('cloudinary.api_key', '') !== '' && Config::obtener('cloudinary.api_secret', '') !== '';
    }

    //Lo que el navegador manda a Cloudinary junto con el archivo para subir una foto de la unidad
    public static function paraSubir(int $unidadId, int $ahora): array
    {
        $parametros = ['folder' => self::carpeta($unidadId), 'timestamp' => $ahora];
        return [
            'cuenta'    => self::cuenta(),
            'api_key'   => Config::obtener('cloudinary.api_key'),
            'timestamp' => $ahora,
            'folder'    => $parametros['folder'],
            'signature' => self::firmar($parametros, Config::obtener('cloudinary.api_secret')),
        ];
    }

    //El public_id de una imagen de nuestra cuenta a partir de su URL, o null si no es nuestra.
    //"https://res.cloudinary.com/cuenta/image/upload/v1700000000/unidades/5/frente.jpg" → "unidades/5/frente"
    public static function publicIdDe(string $url): ?string
    {
        $prefijo = 'https://res.cloudinary.com/' . self::cuenta() . '/image/upload/';
        if (!str_starts_with($url, $prefijo)) {
            return null;
        }
        $ruta = preg_replace('#^v\d+/#', '', substr($url, strlen($prefijo)));
        $publicId = preg_replace('#\.[A-Za-z0-9]+$#', '', (string) $ruta);
        return $publicId === '' ? null : $publicId;
    }

    //Si la URL es de una foto subida a la carpeta de esa unidad (con la firma de esa unidad)
    public static function esDeLaUnidad(string $url, int $unidadId): bool
    {
        $publicId = self::publicIdDe($url);
        return $publicId !== null && preg_match('#^' . preg_quote(self::carpeta($unidadId), '#') . '/[A-Za-z0-9_\-]+$#', $publicId) === 1;
    }

    //Borra la imagen de Cloudinary. Nunca falla: si no está configurada o Cloudinary no responde, queda en el log
    //(la foto ya se quitó de la unidad; lo que queda es una imagen sin usar en la cuenta).
    public static function borrar(string $url): void
    {
        $publicId = self::publicIdDe($url);
        if ($publicId === null || !self::configurada()) {
            return;
        }
        try {
            $parametros = ['public_id' => $publicId, 'timestamp' => time()];
            $cuerpo = $parametros + [
                'api_key'   => Config::obtener('cloudinary.api_key'),
                'signature' => self::firmar($parametros, Config::obtener('cloudinary.api_secret')),
            ];
            $curl = curl_init('https://api.cloudinary.com/v1_1/' . self::cuenta() . '/image/destroy');
            curl_setopt_array($curl, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($cuerpo),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
            ]);
            $respuesta = curl_exec($curl);
            $codigo = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($respuesta === false || $codigo !== 200) {
                Log::error('No se pudo borrar la foto de Cloudinary', null, ['public_id' => $publicId, 'codigo' => $codigo]);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo borrar la foto de Cloudinary', $e, ['public_id' => $publicId]);
        }
    }

    //El nombre de nuestra cuenta de Cloudinary
    public static function cuenta(): string
    {
        return (string) Config::obtener('cloudinary.cuenta', 'ynclnyuh');
    }
}
