<?php

//Pasa a 'finalizada' las reservas cuya estadía ya terminó y a las que nadie les registró el egreso
//(App\Validacion\FinDeEstadia): al día siguiente de la salida. Así el huésped la ve en su historial y no le aparece
//"Extender estadía". Lo corren las tareas frecuentes (tareas-programadas.php). Se corre por consola, desde la raíz:
//
//    php scripts/finalizar-estadias.php             muestra qué cerraría, sin tocar nada
//    php scripts/finalizar-estadias.php --cerrar    las cierra
//
//Es seguro de repetir: solo toca reservas confirmadas con ingreso y sin egreso.
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

use App\Log\Log;
use App\Validacion\FinDeEstadia;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$cerrar = in_array('--cerrar', $argv, true);

try {
    $reservas = $cerrar ? FinDeEstadia::cerrar() : FinDeEstadia::vencidas();
    if ($reservas === []) {
        echo "No hay estadías terminadas sin egreso.\n";
        exit(0);
    }
    //una línea por reserva, para poder seguirlas en los logs de Railway
    foreach ($reservas as $r) {
        $etiqueta = $cerrar ? '[finalizada] ' : '[simulacion] ';
        echo "  $etiqueta reserva {$r['id']} - {$r['unidad_nombre']} - {$r['huesped_nombre']} - salida {$r['salida']}\n";
    }
    echo $cerrar
        ? 'Reservas finalizadas: ' . count($reservas) . "\n"
        : count($reservas) . " reserva(s) terminadas sin egreso. Nada se cerró: volvé a correrlo con --cerrar.\n";
} catch (\Throwable $e) {
    Log::error('No se pudieron finalizar las estadías', $e);
    exit(1);
}
