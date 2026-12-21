<?php

//Corre juntas las tareas que tienen que pasar solas (decisión #54 de docs/pagos-decisiones.md). Es el comando de los
//dos servicios con cron de Railway (docs/despliegue.md, "Tareas programadas"):
//
//    php scripts/tareas-programadas.php frecuentes   cada 10 minutos
//    php scripts/tareas-programadas.php diarias      una vez por día, a las 6 de Argentina
//
//Cada tarea es un script de esta carpeta y corre en su propio proceso, en orden: si una falla, las otras corren igual.
//Todas son seguras de repetir (cada una tiene su candado o su índice único), así que una corrida de más no duplica nada.
//Termina con código 1 si alguna falló, para que Railway lo marque.
//Cada corrida queda anotada en la base (App\Validacion\CorridaDeTareas): el backoffice la ve en "Estado del sistema".
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

use App\Validacion\CorridaDeTareas;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

//Qué corre cada grupo, en orden: [script, argumentos]
const TAREAS = [
    'frecuentes' => [
        ['marcar-expiradas.php', []],                  //anota 'expirada' en las pendientes que no pagaron la seña a tiempo
        ['marcar-no-shows.php', ['--marcar']],         //anota 'no_show' en las confirmadas sin ingreso con el plazo vencido (#67)
        ['finalizar-estadias.php', ['--cerrar']],      //anota 'finalizada' en las que terminaron y nadie registró el egreso
        ['reintentar-devoluciones.php', []],           //confirma o vuelve a mandar las devoluciones pendientes
        ['generar-liquidaciones.php', ['--guardar']],  //calcula las liquidaciones: estadías con ingreso y canceladas con retención
        ['pagar-liquidaciones.php', []],               //las paga con liquidar() del contrato (después de las devoluciones)
        ['sincronizar-calendarios.php', []],        //baja los calendarios de Booking y Airbnb y bloquea esas noches (US3.5)
        ['pedir-backup.php', []],                   //si el último backup tiene más de una hora, se lo pide a GitHub Actions
    ],
    'diarias' => [
        ['cancelar-saldos-vencidos.php', []],           //primero cancela: así una cancelada no recibe recordatorio
        ['enviar-recordatorios.php', ['--enviar']],     //los mails del saldo (RF-25)
        ['borrar-registros-vencidos.php', []],          //los registros que no abrieron el enlace del mail en 24 horas
    ],
];

$grupo = $argv[1] ?? '';
if (!isset(TAREAS[$grupo])) {
    fwrite(STDERR, "Uso: php scripts/tareas-programadas.php frecuentes|diarias\n");
    exit(2);
}

$fallaron = CorridaDeTareas::correr($grupo, TAREAS[$grupo], __DIR__);

echo $fallaron === [] ? "Listo: $grupo sin errores.\n" : 'Fallaron: ' . implode(', ', $fallaron) . "\n";
exit($fallaron === [] ? 0 : 1);
