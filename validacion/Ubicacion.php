<?php

namespace App\Validacion;

// Valida el punto público y las distancias aproximadas informadas por el propietario (mapa, US2.12 y US3.4).
// La dirección exacta nunca se muestra: este punto lo elige el propietario para la búsqueda pública.
final class Ubicacion
{
    // Los campos de la ubicación pública, en el orden de las columnas de unidades
    public const CAMPOS = ['latitud', 'longitud', 'barrio', 'metros_playa', 'metros_centro'];

    // La búsqueda por cercanía: radio si no viene, y el más grande que se acepta. El mapa del listado busca en lo
    // que se ve, así que con el mapa alejado el radio es grande (10000 km cubre todo el país y los países vecinos)
    public const RADIO_POR_DEFECTO_KM = 5;
    public const RADIO_MAXIMO_KM = 10000;
    private const RADIO_TIERRA_METROS = 6371000;

    // Valida la ubicación que manda el propietario. Todo es opcional, pero latitud y longitud van juntas.
    // Devuelve ['error' => mensaje] o los cinco campos listos para guardar (null los que no vinieron).
    public static function validar(array $datos): array
    {
        $ubicacion = [];
        foreach (['latitud' => 90, 'longitud' => 180] as $campo => $limite) {
            $valor = $datos[$campo] ?? '';
            if ($valor === '') {
                $ubicacion[$campo] = null;
            } elseif (!is_numeric($valor) || !is_finite((float) $valor) || abs((float) $valor) > $limite) {
                return ['error' => 'Revisá la latitud y la longitud del punto'];
            } else {
                $ubicacion[$campo] = round((float) $valor, 6);
            }
        }
        if (($ubicacion['latitud'] === null) !== ($ubicacion['longitud'] === null)) {
            return ['error' => 'Completá ambas coordenadas'];
        }
        $barrio = $datos['barrio'] ?? '';
        if (!is_string($barrio) || mb_strlen(trim($barrio)) > 100) {
            return ['error' => 'El barrio puede tener hasta 100 caracteres'];
        }
        $ubicacion['barrio'] = trim($barrio) === '' ? null : trim($barrio);
        foreach (['metros_playa', 'metros_centro'] as $campo) {
            $valor = $datos[$campo] ?? '';
            if ($valor !== '' && ((!is_int($valor) && !is_string($valor)) || !preg_match('/^\d{1,7}$/D', (string) $valor))) {
                return ['error' => 'Indicá las distancias en metros enteros, entre 0 y 9999999'];
            }
            $ubicacion[$campo] = $valor === '' ? null : (int) $valor;
        }
        return $ubicacion;
    }

    // El centro y el radio de una búsqueda por cercanía (GET /buscar?cerca_lat=..&cerca_lng=..&radio_km=..).
    // Devuelve null si no se pidió (los dos vacíos), ['error' => mensaje] o ['latitud', 'longitud', 'radio_metros'].
    public static function validarCercania(string $latitud, string $longitud, string $radioKm): ?array
    {
        if ($latitud === '' && $longitud === '') {
            return null;
        }
        if (!is_numeric($latitud) || !is_numeric($longitud) || abs((float) $latitud) > 90 || abs((float) $longitud) > 180) {
            return ['error' => 'Elegí en el mapa el punto cerca del cual querés buscar'];
        }
        $radio = $radioKm === '' ? (float) self::RADIO_POR_DEFECTO_KM : (is_numeric($radioKm) ? (float) $radioKm : -1.0);
        if ($radio < 0.1 || $radio > self::RADIO_MAXIMO_KM) {
            return ['error' => 'La distancia tiene que ser de 0,1 a ' . self::RADIO_MAXIMO_KM . ' km'];
        }
        return ['latitud' => (float) $latitud, 'longitud' => (float) $longitud, 'radio_metros' => (int) round($radio * 1000)];
    }

    // La distancia en línea recta entre dos puntos, en metros enteros (fórmula del haversine, sobre una Tierra esférica:
    // el error es menor al 0,5 %, de sobra para "a cuánto queda")
    public static function distanciaMetros(float $latitud1, float $longitud1, float $latitud2, float $longitud2): int
    {
        $dLatitud = deg2rad($latitud2 - $latitud1);
        $dLongitud = deg2rad($longitud2 - $longitud1);
        $a = sin($dLatitud / 2) ** 2 + cos(deg2rad($latitud1)) * cos(deg2rad($latitud2)) * sin($dLongitud / 2) ** 2;
        return (int) round(2 * self::RADIO_TIERRA_METROS * asin(min(1.0, sqrt($a))));
    }

    // Solo los campos de la ubicación pública de una fila (de la base o de lo que mandó el front)
    public static function publica(array $fila): array
    {
        return array_intersect_key($fila, array_flip(self::CAMPOS));
    }
}
