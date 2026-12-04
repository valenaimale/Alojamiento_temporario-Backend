<?php

namespace App\Controllers;

use App\Request\Request;
use App\Autorizacion\PermisosUnidad;
use App\Validacion\Estadisticas;
use App\Validacion\ValidadorFechas;
use App\Request\Respuesta;

//Las estadísticas de una unidad en un período (RF-12): ocupación, tarifa promedio, estadía promedio, cancelaciones
//por tramo y huéspedes recurrentes. Las ve el propietario y el administrador asignado a la unidad.
//
//El período se elige por fechas (desde/hasta) o por una temporada de la unidad, que es un atajo para esas mismas
//fechas. Así también se pueden ver y comparar las unidades que no tienen temporadas cargadas.
//
//Comparar dos unidades lado a lado (lo que pidió Marisa) es esta misma ruta pedida dos veces, una por unidad y con
//el mismo período: no hace falta un endpoint aparte.
class EstadisticasController
{
    //El período más largo que se puede pedir de una vez: dos años
    public const MAXIMO_NOCHES = 731;

    //Sin fechas ni temporada y sin temporadas cargadas, se muestran las últimas 30 noches
    public const NOCHES_POR_DEFECTO = 30;

    //GET /unidades/estadisticas?id=5&desde=2026-12-01&hasta=2027-03-01  (hasta es la última noche, incluida)
    //GET /unidades/estadisticas?id=5&temporada_id=3
    //Sin desde/hasta ni temporada_id devuelve la temporada en curso; si ninguna lo está, la última que ya empezó;
    //y si la unidad no tiene temporadas, las últimas 30 noches.
    public function ver()
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::parametroGet('id'));//si no puede, responde y corta acá

        $temporadas = Estadisticas::temporadasDeLaUnidad((int) $unidad['id']);
        $periodo    = $this->periodoPedido($temporadas);

        Respuesta::json([
            'unidad'       => ['id' => (int) $unidad['id'], 'nombre' => $unidad['nombre']],
            'temporadas'   => $temporadas,
            'periodo'      => ['desde' => $periodo['desde'], 'hasta' => $periodo['hasta']],
            'temporada'    => $periodo['temporada'],//la temporada con esas mismas fechas, o null
            'estadisticas' => Estadisticas::calcular(
                Estadisticas::deLaUnidad((int) $unidad['id']),
                $periodo['desde'],
                $periodo['hasta']
            ),
        ]);
    }

    //El período a medir: ['desde' => primera noche, 'hasta' => última noche, 'temporada' => la que coincide o null].
    //Las fechas pedidas tienen prioridad sobre temporada_id. Si algo no se entiende, responde el error y corta.
    private function periodoPedido(array $temporadas): array
    {
        $desde = Request::parametroGet('desde');
        $hasta = Request::parametroGet('hasta');
        if ($desde !== '' || $hasta !== '') {
            $this->validarFechas($desde, $hasta);
            return ['desde' => $desde, 'hasta' => $hasta, 'temporada' => $this->temporadaConFechas($temporadas, $desde, $hasta)];
        }

        $temporada = $this->temporadaPedida($temporadas);
        if ($temporada !== null) {
            return ['desde' => $temporada['fecha_inicio'], 'hasta' => $temporada['fecha_fin'], 'temporada' => $temporada];
        }

        //sin temporadas cargadas: las últimas 30 noches, hasta anoche
        $hoy = ValidadorFechas::hoy();
        return [
            'desde'     => $hoy->modify('-' . self::NOCHES_POR_DEFECTO . ' days')->format('Y-m-d'),
            'hasta'     => $hoy->modify('-1 day')->format('Y-m-d'),
            'temporada' => null,
        ];
    }

    //Las dos fechas tienen que venir, ser fechas reales, estar en orden y no abarcar más de dos años
    private function validarFechas(string $desde, string $hasta): void
    {
        $inicio = ValidadorFechas::fecha($desde);
        $fin    = ValidadorFechas::fecha($hasta);
        $error = match (true) {
            $inicio === null || $fin === null => 'Elegí las fechas desde y hasta',
            $fin < $inicio                    => 'La fecha hasta no puede ser anterior a la fecha desde',
            ValidadorFechas::noches($inicio, $fin) + 1 > self::MAXIMO_NOCHES => 'El período puede ser de hasta dos años',
            default                           => null,
        };
        if ($error !== null) {
            Respuesta::json(['error' => $error], 422);
            exit;
        }
    }

    //La temporada de la unidad que va exactamente de $desde a $hasta (el front la eligió como atajo), o null
    private function temporadaConFechas(array $temporadas, string $desde, string $hasta): ?array
    {
        foreach ($temporadas as $temporada) {
            if ($temporada['fecha_inicio'] === $desde && $temporada['fecha_fin'] === $hasta) {
                return $temporada;
            }
        }
        return null;
    }

    //La temporada que pidió el front, o la que corresponde mostrar primero. $temporadas viene de la más nueva a la
    //más vieja: la primera que ya empezó es la que está en curso o, si ninguna lo está, la última que terminó.
    //Si todas son futuras (una unidad nueva), la más próxima a hoy, que es la última de la lista.
    private function temporadaPedida(array $temporadas): ?array
    {
        $pedida = Request::enteroDeLaUrl('temporada_id');
        if ($pedida !== null) {
            foreach ($temporadas as $temporada) {
                if ($temporada['id'] === $pedida) {
                    return $temporada;
                }
            }
            //la temporada no existe o es de otra unidad: se responde igual que con una unidad ajena, sin decir cuál es
            Respuesta::json(['error' => 'No encontramos esa temporada'], 404);
            exit;
        }

        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        foreach ($temporadas as $temporada) {
            if ($temporada['fecha_inicio'] <= $hoy) {
                return $temporada;
            }
        }
        return $temporadas === [] ? null : end($temporadas);
    }
}
