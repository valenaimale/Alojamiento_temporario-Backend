<?php

//Sincroniza la agenda con Booking y Airbnb (US3.5, RF-16): baja el calendario iCal de cada unidad y bloquea acá
//las noches que allá están ocupadas, así no se vende dos veces la misma noche. Lo corre el cron de las tareas
//frecuentes. Se corre por consola, desde la raíz del backend:
//
//    php scripts/sincronizar-calendarios.php             # todos los calendarios
//    php scripts/sincronizar-calendarios.php --unidad=5  # solo los de una unidad
//
//Es seguro correrlo cada pocos minutos: un evento que no cambió no se vuelve a escribir. Un calendario que no
//responde no frena a los demás ni libera lo que ya estaba bloqueado: se le anota el error (calendarios_externos
//.ultimo_error) y el propietario lo ve en la pantalla de su unidad. Un enlace que no anda (no responde, no es un
//iCal) es un aviso: lo arregla el propietario, así que el script sale con 0 y el cron no se marca como fallido.
//Sale con 1 solo si falló algo nuestro (no se pudieron guardar los bloqueos).
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

use App\Database\Conexion;
use App\Validacion\SincronizacionDeCalendarios;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$unidadId = null;
foreach (array_slice($argv, 1) as $argumento) {
    if (str_starts_with($argumento, '--unidad=')) {
        $unidadId = (int) substr($argumento, strlen('--unidad='));
    }
}

$pdo = Conexion::obtener();
if ((int) $pdo->query("SELECT GET_LOCK('sincronizar_calendarios', 0)")->fetchColumn() !== 1) {
    echo "Ya hay otra copia del script corriendo: no hago nada.\n";
    exit(0);
}

$resultados = SincronizacionDeCalendarios::sincronizar($unidadId);

$conError = 0;//solo las fallas nuestras: las de un enlace del propietario son avisos
foreach ($resultados as $resultado) {
    $linea = sprintf(
        'Unidad %d · %s: %d bloqueados, %d liberados',
        $resultado['unidad_id'],
        $resultado['nombre'],
        $resultado['bloqueadas'],
        $resultado['liberadas']
    );
    if ($resultado['conflictos'] !== []) {
        $linea .= ', ' . count($resultado['conflictos']) . ' sin bloquear porque esas noches ya estaban ocupadas';
    }
    if ($resultado['error'] !== null && $resultado['error_del_enlace']) {
        $linea .= ' · AVISO (el enlace lo tiene que revisar el propietario): ' . $resultado['error'];
    } elseif ($resultado['error'] !== null) {
        $conError++;
        $linea .= ' · ERROR: ' . $resultado['error'];
    }
    echo "$linea\n";
}

if ($resultados === []) {
    echo "No hay calendarios cargados\n";
}

$pdo->query("SELECT RELEASE_LOCK('sincronizar_calendarios')");

exit($conError > 0 ? 1 : 0);
