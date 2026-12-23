<?php

//Vuelve a mandar las devoluciones que no salieron al cancelar (L2-3): las de pagos con tipo 'devolucion',
//estado 'pendiente' y sin tx_hash, porque la red falló. Plan de la entrega del 80 %, Rol 2.
//Se corre por consola, desde la raíz del backend, a mano o con un cron de Railway:
//
//    php scripts/reintentar-devoluciones.php
//
//Además confirma las que salieron pero no llegaron a confirmarse en el momento (tienen tx_hash y siguen 'pendiente'):
//si la red las confirmó, quedan 'confirmado'; si revirtieron o la red ya no las tiene, se les borra el tx_hash para
//mandarlas de nuevo.
//Usa el mismo firmador que la app (pagos.firmador) y solo toca las devoluciones de su red.
//Para no mandar dos veces la misma devolución:
//  - solo toma las que tienen más de 5 minutos (las recién creadas las está mandando la cancelación);
//  - un candado de MySQL (GET_LOCK) impide que corran dos copias del script al mismo tiempo;
//  - igual, el contrato no deja devolver más ETH del que entró para esa reserva.

use App\Log\Evento;
use App\Database\Conexion;
use App\Log\Log;
use App\Mail\AvisoPagoMail;
use App\Validacion\Firmadores;
use App\Validacion\VencimientoReserva;

//por si alguien lo deja dentro de la carpeta pública por error: desde el navegador no corre
if (php_sapi_name() !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$pdo = Conexion::obtener();
if ((int) $pdo->query("SELECT GET_LOCK('reintentar_devoluciones', 0)")->fetchColumn() !== 1) {
    echo "Ya hay otra copia del script corriendo: no hago nada.\n";
    exit(0);
}

$firmador = Firmadores::configurado();

//Le avisa por mail al huésped que ya le llegó la devolución de la reserva $reservaId (la campanita sale del evento
//devolucion.confirmada). Nunca corta el script: AvisoPagoMail deja el error en el log.
$avisarLlegada = function (int $reservaId, string $montoPesos) use ($pdo): void {
    $consulta = $pdo->prepare(
        'SELECT h.id, h.nombre, h.mail, u.nombre AS unidad FROM reservas r
         JOIN usuarios h ON h.id = r.huesped_id JOIN unidades u ON u.id = r.unidad_id WHERE r.id = ?'
    );
    $consulta->execute([$reservaId]);
    $fila = $consulta->fetch();
    if ($fila !== false) {
        AvisoPagoMail::devolucionConfirmada($fila, $fila['unidad'], $montoPesos);
    }
};

//1. Las que ya salieron: ¿se confirmaron?
$enCamino = $pdo->prepare(
    "SELECT id, reserva_id, tx_hash, monto_pesos FROM pagos
     WHERE tipo = 'devolucion' AND estado = 'pendiente' AND tx_hash IS NOT NULL AND red = ?
       AND creado_en < UTC_TIMESTAMP() - INTERVAL 5 MINUTE
     ORDER BY id"
);
$enCamino->execute([$firmador->red()]);
foreach ($enCamino->fetchAll() as $pago) {
    try {
        $estado = $firmador->estado($pago['tx_hash']);
    } catch (\Throwable $e) {
        Log::error('No se pudo consultar una devolución en camino', $e, ['pago_id' => $pago['id']]);
        continue;
    }
    if ($estado === true) {
        $pdo->prepare("UPDATE pagos SET estado = 'confirmado', confirmado_en = ? WHERE id = ?")->execute([VencimientoReserva::ahora(), $pago['id']]);
        Evento::registrar('devolucion.confirmada', ['reserva_id' => (int) $pago['reserva_id']],
            ['monto_pesos' => $pago['monto_pesos'], 'tx_hash' => $pago['tx_hash']]);
        $avisarLlegada((int) $pago['reserva_id'], $pago['monto_pesos']);
        echo "Reserva {$pago['reserva_id']}: la devolución {$pago['tx_hash']} se confirmó.\n";
    } elseif ($estado === false) {
        $pdo->prepare('UPDATE pagos SET tx_hash = NULL WHERE id = ?')->execute([$pago['id']]);
        echo "Reserva {$pago['reserva_id']}: la devolución {$pago['tx_hash']} no salió; se vuelve a mandar.\n";
    }
}

//2. Las que no salieron: se mandan de nuevo
$consulta = $pdo->prepare(
    "SELECT id, reserva_id, billetera, monto_wei, monto_pesos FROM pagos
     WHERE tipo = 'devolucion' AND estado = 'pendiente' AND tx_hash IS NULL AND red = ?
       AND creado_en < UTC_TIMESTAMP() - INTERVAL 5 MINUTE
     ORDER BY id"
);
$consulta->execute([$firmador->red()]);
$pendientes = $consulta->fetchAll();

if ($pendientes === []) {
    echo "No hay devoluciones pendientes.\n";
    $pdo->query("SELECT RELEASE_LOCK('reintentar_devoluciones')");
    exit(0);
}

$fallidas = 0;
foreach ($pendientes as $pago) {
    try {
        $envio = $firmador->devolver((int) $pago['reserva_id'], $pago['billetera'], $pago['monto_wei']);
        $pdo->prepare('UPDATE pagos SET tx_hash = ?, estado = ?, confirmado_en = ? WHERE id = ?')->execute([
            strtolower($envio->txHash), $envio->confirmada ? 'confirmado' : 'pendiente',
            $envio->confirmada ? VencimientoReserva::ahora() : null, $pago['id'],
        ]);
        Evento::registrar($envio->confirmada ? 'devolucion.confirmada' : 'devolucion.enviada', ['reserva_id' => (int) $pago['reserva_id']],
            ['monto_pesos' => $pago['monto_pesos'], 'tx_hash' => strtolower($envio->txHash), 'reintento' => true]);
        if ($envio->confirmada) {
            $avisarLlegada((int) $pago['reserva_id'], $pago['monto_pesos']);
        }
        echo "Reserva {$pago['reserva_id']}: devolución de \${$pago['monto_pesos']} mandada ({$envio->txHash}).\n";
    } catch (\Throwable $e) {
        $fallidas++;
        Log::error('No se pudo reintentar la devolución', $e, ['reserva_id' => $pago['reserva_id'], 'pago_id' => $pago['id']]);
        echo "Reserva {$pago['reserva_id']}: no se pudo mandar la devolución ({$e->getMessage()}).\n";
    }
}

$pdo->query("SELECT RELEASE_LOCK('reintentar_devoluciones')");
exit($fallidas > 0 ? 1 : 0);
