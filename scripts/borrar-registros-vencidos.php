<?php

//Borra los registros pendientes vencidos: los de quienes se registraron y no abrieron el enlace del mail en 24 horas
//(App\Validacion\RegistroPendiente). No hay nada que avisar: si la persona quiere la cuenta, se registra de nuevo.
//Se corre por consola, desde la raíz del backend, a mano o con las tareas diarias (tareas-programadas.php):
//
//    php scripts/borrar-registros-vencidos.php
//
//También borra los eventos de más de un año (App\Log\Evento::DIAS_QUE_SE_GUARDAN) y las notificaciones viejas
//(las leídas de más de 90 días y todas las de más de un año: App\Validacion\Notificaciones), y las corridas de las
//tareas programadas de más de 30 días (App\Validacion\CorridaDeTareas).
//Es seguro de repetir: cada DELETE solo toca los vencidos.

use App\Validacion\CorridaDeTareas;
use App\Validacion\Notificaciones;
use App\Log\Evento;
use App\Log\Log;
use App\Validacion\RegistroPendiente;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

try {
    $cantidad = RegistroPendiente::borrarVencidos();
    echo "Registros pendientes vencidos borrados: $cantidad.\n";
    $eventos = Evento::borrarViejos();
    echo "Eventos de más de un año borrados: $eventos.\n";
    $notificaciones = Notificaciones::borrarViejas();
    echo "Notificaciones viejas borradas: $notificaciones.\n";
    $corridas = CorridaDeTareas::borrarViejas();
    echo "Corridas de tareas de más de 30 días borradas: $corridas.\n";
} catch (\Throwable $e) {
    Log::error('No se pudieron borrar los registros pendientes vencidos', $e);
    exit(1);
}
