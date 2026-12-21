<?php

//Pide el backup de la base a GitHub Actions si el último tiene más de una hora (App\Validacion\PedidoDeBackup).
//Lo corre el cron de las tareas frecuentes de Railway, que es puntual; el horario de GitHub queda como respaldo.
//Se corre por consola, desde la raíz del backend:
//
//    php scripts/pedir-backup.php
//
//Sin la variable GITHUB_TOKEN_BACKUP no hace nada y sale con 0. Sale con 1 si GitHub respondió con un error.
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

use App\Validacion\PedidoDeBackup;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

try {
    echo PedidoDeBackup::pedirSiHaceFalta() . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "No se pudo pedir el backup: {$e->getMessage()}\n");
    exit(1);
}
