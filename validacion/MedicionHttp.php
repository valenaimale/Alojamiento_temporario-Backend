<?php

namespace App\Validacion;

use App\Log\Log;

//Mide cada pedido HTTP para las métricas de Prometheus (tráfico, errores y latencia: tres de las cuatro señales
//doradas). Lo llama bootstrap.php al terminar cada pedido. Nunca lanza excepciones: si no puede anotar, el pedido
//del usuario no se entera.
class MedicionHttp
{
    //Los límites de los "baldes" del histograma de latencia, en segundos: cuántos pedidos tardaron hasta 50 ms,
    //hasta 100 ms, etc. Con eso Prometheus calcula el percentil 95 (histogram_quantile)
    public const LIMITES = ['0.05', '0.1', '0.25', '0.5', '1', '2.5', '5'];

    //Anota un pedido: la ruta ("GET@/buscar", u "otra" si no existe: así un robot que prueba rutas al azar no crea
    //miles de series), el código HTTP y cuánto tardó en segundos
    public static function anotar(string $ruta, int $codigo, float $segundos): void
    {
        try {
            $valores = [
                "pedidos\t$ruta\t$codigo"  => 1,
                "duracion_suma\t$ruta"     => $segundos,
                "duracion_cantidad\t$ruta" => 1,
            ];
            foreach (self::LIMITES as $limite) {
                if ($segundos <= (float) $limite) {
                    $valores["duracion_balde\t$ruta\t$limite"] = 1;
                }
            }
            AlmacenMetricas::sumar($valores);
        } catch (\Throwable $e) {
            Log::warning('No se pudo anotar la métrica del pedido', $e);
        }
    }
}
