<?php

//Aplica en la base de producción todas las migraciones pendientes, antes de desplegar el código que las usa.
//Lo corre el job "migrar" del CI (.github/workflows/ci.yml) en cada push a main, con los secretos DB_* de GitHub:
//así cualquiera del equipo mergea un PR con una migración y se aplica sola (docs/despliegue.md, "Migraciones").
//
//Reutiliza la conexión y el TLS de la aplicación (Conexion), así que no hace falta phinx.php en ningún lado.
//No carga seeds. Si algo falla, termina con código 1 y el CI no despliega: producción sigue con el código anterior,
//que no conoce las columnas nuevas, en vez de con código nuevo sobre una base vieja (lo que pasó con el #66).
//
//Cuidados:
//  - exige que la base ya tenga historial (phinxlog con filas): nunca arma una base desde cero, por si DB_NAME
//    apunta a una base equivocada;
//  - un candado de MySQL evita que dos despliegues migren a la vez;
//  - aplica también una migración pendiente más vieja que la última aplicada (dos PRs con migraciones mergeados
//    en otro orden), en orden de versión, como `phinx migrate`;
//  - al final controla que no quede ninguna pendiente.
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

$pdo = null;
$candado = null;
try {
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $variable) {
        if (getenv($variable) === false || trim(getenv($variable)) === '') {
            throw new RuntimeException("Falta configurar $variable para migrar la base.");
        }
    }
    $pdo = Conexion::obtener();
    $nombre = $pdo->query('SELECT DATABASE()')->fetchColumn();

    $llave = 'haylugar_migrar_' . substr(hash('sha256', $nombre), 0, 32);
    $consulta = $pdo->prepare('SELECT GET_LOCK(?, 30)');
    $consulta->execute([$llave]);
    if ((int) $consulta->fetchColumn() !== 1) {
        throw new RuntimeException('Otro despliegue está migrando la base. Volvé a intentarlo cuando termine.');
    }
    $candado = $llave;
    $pdo->exec('SET SESSION lock_wait_timeout = 30');

    $aplicadas = versionesAplicadas($pdo);
    if ($aplicadas === []) {
        throw new RuntimeException('La base no tiene historial de migraciones: no se arma una base desde cero. Revisá DB_NAME.');
    }

    $manager = new Manager(new Config([
        'paths' => ['migrations' => RAIZ . '/db/migrations'],
        'environments' => [
            'default_migration_table' => 'phinxlog', 'default_environment' => 'produccion',
            'produccion' => ['adapter' => 'mysql', 'connection' => $pdo, 'name' => $nombre, 'charset' => 'utf8mb4'],
        ],
    ]), new ArrayInput([]), new ConsoleOutput());
    $todas = array_map('intval', array_keys($manager->getMigrations('produccion')));
    $pendientes = array_values(array_diff($todas, $aplicadas));
    sort($pendientes);

    if ($pendientes === []) {
        echo "No hay migraciones pendientes.\n";
    } else {
        echo 'Migraciones pendientes: ' . implode(', ', $pendientes) . "\n";
        $manager->migrate('produccion');//todas las pendientes, en orden de versión
    }

    $faltan = array_diff($todas, versionesAplicadas($pdo));
    if ($faltan !== []) {
        throw new RuntimeException('Quedaron migraciones sin aplicar: ' . implode(', ', $faltan));
    }
    echo 'Base al día: ' . count($todas) . " migraciones aplicadas.\n";
} catch (Throwable $error) {
    //Un error de la base puede traer el host o el usuario en el mensaje: no se imprime en el log del CI
    fwrite(STDERR, $error instanceof PDOException
        ? "No se pudo migrar la base (error de MySQL). El despliegue se detiene.\n"
        : $error->getMessage() . "\n");
    exit(1);
} finally {
    if ($candado !== null) {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$candado]);
    }
}

//Las versiones que ya figuran en phinxlog, o [] si la tabla no existe o está vacía
function versionesAplicadas(PDO $pdo): array
{
    $existe = $pdo->query("SELECT COUNT(*) FROM information_schema.tables
                           WHERE table_schema = DATABASE() AND table_name = 'phinxlog'")->fetchColumn();
    if ((int) $existe === 0) {
        return [];
    }
    return array_map('intval', $pdo->query('SELECT version FROM phinxlog')->fetchAll(PDO::FETCH_COLUMN));
}
