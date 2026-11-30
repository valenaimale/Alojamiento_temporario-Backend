<?php

// Preparación del despliegue: aplica RF-27 y la limpieza previa de parámetros obsoletos, antes de servir el código nuevo.
// Reutiliza la conexión y el TLS de la aplicación. No carga seeds ni ejecuta migraciones anteriores pendientes.
use App\Database\Conexion;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}
define('RAIZ', dirname(__DIR__));
require RAIZ . '/vendor/autoload.php';

$version = 20261130120000;
// Revisada: elimina dos parámetros que el cobro actual ya no usa y actualiza una descripción.
// No cambia reservas, pagos ni el valor de dias_cobro_saldo.
$permitidas = [20261120180000, $version];
$pdo = null;
$candado = null;
try {
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $variable) {
        if (getenv($variable) === false || trim(getenv($variable)) === '') {
            throw new RuntimeException("Falta configurar $variable para preparar el despliegue.");
        }
    }
    $pdo = Conexion::obtener();
    $nombre = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $llave = 'haylugar_rf27_' . substr(hash('sha256', $nombre), 0, 32);
    $consulta = $pdo->prepare('SELECT GET_LOCK(?, 30)');
    $consulta->execute([$llave]);
    if ((int) $consulta->fetchColumn() !== 1) {
        throw new RuntimeException('Otro despliegue está preparando la base. Volvé a intentarlo al terminar.');
    }
    $candado = $llave;
    $pdo->exec('SET SESSION lock_wait_timeout = 30');

    // Exigir un historial existente evita inicializar por accidente una base equivocada o incompleta.
    $aplicadas = array_map('intval', $pdo->query('SELECT version FROM phinxlog')->fetchAll(PDO::FETCH_COLUMN));
    $config = new Config([
        'paths' => ['migrations' => RAIZ . '/db/migrations'],
        'environments' => [
            'default_migration_table' => 'phinxlog', 'default_environment' => 'despliegue',
            'despliegue' => ['adapter' => 'mysql', 'connection' => $pdo, 'name' => $nombre, 'charset' => 'utf8mb4'],
        ],
    ]);
    $manager = new Manager($config, new ArrayInput([]), new ConsoleOutput());
    $migraciones = $manager->getMigrations('despliegue');
    foreach (array_keys($migraciones) as $anterior) {
        if ($anterior < $version && !in_array((int) $anterior, $permitidas, true)
            && !in_array((int) $anterior, $aplicadas, true)) {
            throw new RuntimeException("Falta la migración anterior $anterior. No se aplica automáticamente.");
        }
    }
    foreach ($permitidas as $pendiente) {
        if (!in_array($pendiente, $aplicadas, true)) {
            $manager->executeMigration('despliegue', $migraciones[$pendiente]);
        }
    }
    // Comprobar el esquema incluso cuando el historial indica que ya fue migrado.
    $pdo->query('SELECT cambio_de_reserva_id FROM reservas LIMIT 0');
    $pdo->query('SELECT reserva_id, reserva_pago_id, estado FROM cambios_de_fecha LIMIT 0');
    echo "RF-27: migración $version aplicada y esquema verificado.\n";
} catch (Throwable $error) {
    // No imprimir DSN, usuarios ni credenciales de conexión en el log del despliegue.
    fwrite(STDERR, $error instanceof PDOException
        ? "No se pudo verificar o preparar el esquema RF-27. El despliegue se detiene.\n"
        : $error->getMessage() . "\n");
    exit(1);
} finally {
    if ($candado !== null) {
        $liberar = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $liberar->execute([$candado]);
    }
}
