<?php

//Le recuerda por mail a cada huésped que tenga el saldo de su reserva sin pagar (RF-25).
//Pensado para un cron diario de Railway, pero se puede correr a mano. Desde la raíz del backend:
//
//    php scripts/enviar-recordatorios.php            muestra a quién le escribiría, sin mandar nada
//    php scripts/enviar-recordatorios.php --enviar    manda los mails
//
//Quién recibe un recordatorio lo decide App\Validacion\CobroDelSaldo (decisión #75 de docs/pagos-decisiones.md):
//salen 3 días antes del último día para pagar (la fecha_cobro), el día anterior y el mismo día. Corre con las
//tareas diarias (6 de Argentina), así el del mismo día llega a la mañana.
//Cada mail dice hasta qué día se puede pagar el saldo (hasta las 23:59 de la fecha de cobro, sin días de gracia) y
//que, pasado ese plazo, la reserva se cancela sola (#23). Una reserva ya cancelada, o a la que se le pasó ese
//plazo, no recibe más recordatorios. Una reserva grupal recibe uno solo para todas sus unidades.
//Correrlo dos veces el mismo día no manda nada dos veces: cada recordatorio se anota antes de mandarse
//y la base no deja anotar dos veces el mismo (índice único de reserva_id y número).
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

use App\Log\Evento;
use App\Mail\RecordatorioSaldo;
use App\Validacion\CobroDelSaldo;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$enviar = in_array('--enviar', $argv, true);

$pendientes = CobroDelSaldo::pendientes();
if ($pendientes === []) {
    echo "No hay recordatorios para mandar.\n";
    exit(0);
}

echo count($pendientes) . " recordatorio(s) para mandar.\n";
if (!$enviar) {
    echo "Nada se mando: volve a correrlo con --enviar.\n";
}

$enviados = 0;
foreach ($pendientes as $recordatorio) {
    $detalle = "reserva {$recordatorio['reserva_id']} - {$recordatorio['unidad']} - "
        . "{$recordatorio['huesped']['nombre']} <{$recordatorio['huesped']['mail']}> - "
        . "debe {$recordatorio['debe']} - paga hasta el {$recordatorio['limite']} - "
        . "recordatorio {$recordatorio['numero']}"
        . ($recordatorio['ultimo'] ? ' (el ultimo)' : '');

    if (!$enviar) {
        echo "  [simulacion] $detalle\n";
        continue;
    }

    //Se anota primero y se manda después: si el mail falla, no se vuelve a intentar en esta corrida
    //(queda en el log) y el huésped no recibe tres mails iguales por un error de red.
    if (!CobroDelSaldo::anotar($recordatorio['reserva_id'], $recordatorio['numero'])) {
        echo "  [salteado]   $detalle (ya estaba anotado)\n";
        continue;
    }
    //en una reserva grupal, el mismo recordatorio cuenta para todas sus unidades (CobroDelSaldo::juntarGrupos)
    foreach ($recordatorio['otras_reservas'] as $otra) {
        CobroDelSaldo::anotar($otra, $recordatorio['numero']);
    }
    RecordatorioSaldo::enviar($recordatorio);
    //el evento deja también la notificación en la campanita del huésped. En una grupal lleva todas las unidades
    //(juntarGrupos ya las juntó en 'unidad'), no solo la de la reserva con la que se registra el evento
    Evento::registrar('reserva.recordatorio_saldo', ['reserva_id' => $recordatorio['reserva_id'], 'usuario_id' => $recordatorio['huesped']['id']], [
        'debe' => $recordatorio['debe'], 'limite' => $recordatorio['limite'], 'numero' => $recordatorio['numero'],
        'unidades' => $recordatorio['unidad'], 'vence_hoy' => $recordatorio['vence_hoy'],
        'grupal' => $recordatorio['grupo_id'] !== null,
    ]);
    $enviados++;
    echo "  [enviado]    $detalle\n";
}

if ($enviar) {
    echo "Recordatorios enviados: $enviados\n";
}
