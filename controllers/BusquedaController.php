<?php

namespace App\Controllers;

use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\Estadia;
use App\Validacion\Ubicacion;
use App\Validacion\UnidadGrupal;

//La búsqueda de unidades disponibles (US3.2). Es pública: se usa con o sin sesión.
//Fechas obligatorias; localidad opcional (sin localidad, busca en todos los destinos). Cercanía opcional: con un
//punto (cerca_lat, cerca_lng) y un radio (radio_km), solo las unidades a esa distancia, de la más cercana a la más lejana.
//Además de las unidades sueltas, trae las unidades grupales que corresponden a esa búsqueda (US4.4, UnidadGrupal).
class BusquedaController
{
    private const MAXIMO_PERSONAS = 50;

    //GET /buscar?localidad_id=1&ingreso=2026-12-05&egreso=2026-12-10&personas=4[&cerca_lat=-36.9&cerca_lng=-56.7&radio_km=3]
    //Las unidades publicadas, disponibles, con capacidad suficiente y que se pueden reservar en esas fechas
    //(Estadia::calcular), con el precio total. Ordenadas de la más barata a la más cara; con cercanía, de la más
    //cercana a la más lejana, y cada una con su distancia_metros al punto.
    public function buscar()
    {
        $fechas = Estadia::validarFechas(Request::parametroGet('ingreso'), Request::parametroGet('egreso'));
        if (isset($fechas['error'])) {
            return Respuesta::error($fechas['error']);
        }
        $personas = Request::enteroDeLaUrl('personas', 1, self::MAXIMO_PERSONAS);
        if ($personas === null) {
            return Respuesta::error('Indicá cuántas personas van a ser (de 1 a ' . self::MAXIMO_PERSONAS . ')');
        }

        $pdo = Conexion::obtener();
        $localidadId = null;
        $centro = null;
        if (Request::parametroGet('localidad_id') !== '') {
            $localidadId = Request::enteroDeLaUrl('localidad_id');
            $consulta = $pdo->prepare('SELECT latitud, longitud FROM localidades WHERE id = ? AND activa = 1');
            $consulta->execute([$localidadId ?? 0]);
            $localidad = $localidadId === null ? false : $consulta->fetch();
            if ($localidad === false) {
                return Respuesta::error('Elegí una localidad de la lista');
            }
            //el centro de la localidad, para que el mapa del listado arranque ahí (null si no tiene cargado)
            $centro = $localidad['latitud'] === null ? null : ['latitud' => $localidad['latitud'], 'longitud' => $localidad['longitud']];
        }
        $cerca = Ubicacion::validarCercania(
            Request::parametroGet('cerca_lat'), Request::parametroGet('cerca_lng'), Request::parametroGet('radio_km')
        );
        if (isset($cerca['error'])) {
            return Respuesta::error($cerca['error']);
        }

        //las candidatas: publicadas, disponibles, en una localidad activa y con lugar para todos
        $sql = 'SELECT u.id, u.nombre, u.capacidad, u.latitud, u.longitud, u.barrio, u.metros_playa, u.metros_centro, l.nombre AS localidad, l.provincia,
                       (SELECT f.url FROM fotos_unidad f WHERE f.unidad_id = u.id AND f.orden = 0) AS foto_principal
                FROM unidades u
                JOIN localidades l ON l.id = u.localidad_id
                WHERE u.estado_publicacion = \'publicada\' AND u.disponible = 1 AND l.activa = 1 AND u.capacidad >= ?';
        $parametros = [$personas];
        if ($localidadId !== null) {
            $sql .= ' AND u.localidad_id = ?';
            $parametros[] = $localidadId;
        }
        if ($cerca !== null) {
            $sql .= ' AND u.latitud IS NOT NULL';//sin punto cargado no se sabe a cuánto queda
        }
        $consulta = $pdo->prepare($sql);
        $consulta->execute($parametros);

        $candidatas = [];
        foreach ($consulta->fetchAll() as $unidad) {
            $unidad['distancia'] = $cerca === null ? null : $this->distancia($cerca, $unidad);
            if ($cerca === null || $unidad['distancia'] <= $cerca['radio_metros']) {
                $candidatas[] = $unidad;
            }
        }

        //las estadías de todas (las sueltas y las de las grupales) juntas: la cantidad de consultas no depende de
        //cuántas unidades haya
        $grupales = $this->grupalesActivas($localidadId);
        $deGrupales = UnidadGrupal::vigentesDeVarias(array_column($grupales, 'id'));
        $reservables = array_merge(...array_values(array_map(UnidadGrupal::reservables(...), $deGrupales)));
        $estadias = Estadia::calcularVarias(
            [...array_column($candidatas, 'id'), ...array_column($reservables, 'id')], $fechas['ingreso'], $fechas['egreso']
        );

        //de las candidatas, las que se pueden reservar en esas fechas
        $unidades = [];
        foreach ($candidatas as $unidad) {
            $distancia = $unidad['distancia'];
            $estadia = $estadias[$unidad['id']];
            if (!$estadia['disponible']) {
                continue;
            }
            $unidades[] = [
                'id'             => (int) $unidad['id'],
                'nombre'         => $unidad['nombre'],
                'localidad'      => $unidad['localidad'],
                'provincia'      => $unidad['provincia'],
                'capacidad'      => (int) $unidad['capacidad'],
                'foto_principal' => $unidad['foto_principal'],
                'noches'         => $estadia['noches'],
                //con el descuento por estadía larga (#69): el front muestra el precio anterior tachado
                'importe_sin_descuento' => $estadia['importe_sin_descuento'],
                'porcentaje_descuento'  => $estadia['porcentaje_descuento'],
                'precio_total'   => $estadia['precio_total'],
                ...($unidad['latitud'] === null ? [] : ['ubicacion' => Ubicacion::publica($unidad)]),
                ...($distancia === null ? [] : ['distancia_metros' => $distancia]),
            ];
        }
        usort($unidades, fn ($a, $b) => ($a['distancia_metros'] ?? 0) <=> ($b['distancia_metros'] ?? 0)
            ?: (float) $a['precio_total'] <=> (float) $b['precio_total']);

        Respuesta::json([
            'unidades' => $unidades,
            'grupales' => $this->armarGrupales($grupales, $deGrupales, $estadias, $personas, $cerca),
            'centro'   => $centro,
        ]);
    }

    //Metros desde el centro de la búsqueda por cercanía hasta el punto público de la unidad
    private function distancia(array $cerca, array $unidad): int
    {
        return Ubicacion::distanciaMetros($cerca['latitud'], $cerca['longitud'], (float) $unidad['latitud'], (float) $unidad['longitud']);
    }

    //Las unidades grupales activas (de esa localidad, si vino)
    private function grupalesActivas(?int $localidadId): array
    {
        $sql = 'SELECT g.id, g.titulo, l.nombre AS localidad, l.provincia
                FROM unidades_grupales g
                JOIN localidades l ON l.id = g.localidad_id
                WHERE g.activa = 1 AND l.activa = 1';
        $parametros = [];
        if ($localidadId !== null) {
            $sql .= ' AND g.localidad_id = ?';
            $parametros[] = $localidadId;
        }
        $consulta = Conexion::obtener()->prepare($sql);
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    //Las grupales armadas para esas fechas y personas: solo con sus unidades libres, y solo las que corresponde
    //mostrar (UnidadGrupal::combinar). De la más barata a la más cara.
    //Con cercanía, solo las que tienen alguna de esas unidades dentro del radio, con la distancia de la más cercana.
    private function armarGrupales(array $activas, array $unidades, array $estadias, int $personas, ?array $cerca): array
    {
        $grupales = [];
        foreach ($activas as $grupal) {
            $armada = UnidadGrupal::combinar($unidades[$grupal['id']], $estadias, $personas);
            if ($armada === null) {
                continue;
            }
            $distancia = $cerca === null ? null : $this->distanciaGrupal($cerca, $armada['unidades']);
            if ($cerca !== null && ($distancia === null || $distancia > $cerca['radio_metros'])) {
                continue;
            }
            $grupales[] = [
                'id'                    => (int) $grupal['id'],
                'titulo'                => $grupal['titulo'],
                'localidad'             => $grupal['localidad'],
                'provincia'             => $grupal['provincia'],
                'capacidad'             => $armada['capacidad'],
                'noches'                => $armada['noches'],
                'importe_sin_descuento' => $armada['importe_sin_descuento'],
                'precio_total'          => $armada['precio_total'],
                //las unidades que ofrece para estas fechas, para la tarjeta (nombre, lugar y foto de cada una) y para el
                //mapa: el punto público y el precio de cada unidad, así se ve un pin por cada una
                'unidades'              => array_map(fn ($u) => [
                    'id'             => (int) $u['id'],
                    'nombre'         => $u['nombre'],
                    'capacidad'      => (int) $u['capacidad'],
                    'foto_principal' => $u['foto_principal'],
                    'precio_total'   => $u['estadia']['precio_total'],
                    ...($u['latitud'] === null ? [] : ['ubicacion' => Ubicacion::publica($u)]),
                ], $armada['unidades']),
                ...($distancia === null ? [] : ['distancia_metros' => $distancia]),
            ];
        }
        usort($grupales, fn ($a, $b) => ($a['distancia_metros'] ?? 0) <=> ($b['distancia_metros'] ?? 0)
            ?: (float) $a['precio_total'] <=> (float) $b['precio_total']);
        return $grupales;
    }

    //La distancia de la unidad más cercana de un grupo (de las que tienen punto cargado), o null si ninguna lo tiene
    private function distanciaGrupal(array $cerca, array $unidades): ?int
    {
        $conPunto = array_filter($unidades, fn (array $u) => $u['latitud'] !== null);
        $distancias = array_map(fn (array $u) => $this->distancia($cerca, $u), $conPunto);
        return $distancias === [] ? null : min($distancias);
    }
}
