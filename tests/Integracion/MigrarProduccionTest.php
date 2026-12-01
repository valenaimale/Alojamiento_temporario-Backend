<?php

namespace Tests\Integracion;

use PDO;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Soporte\EntornoDePrueba;

//scripts/migrar-produccion.php, el paso del CI que migra la base de producción antes de desplegar.
//Cada test usa una base propia y descartable: nunca toca la base compartida de los tests ni producción.
final class MigrarProduccionTest extends TestCase
{
    private PDO $servidor;
    private PDO $db;
    private Manager $manager;
    private array $entorno;
    private string $nombre;
    private array $versiones;

    //Crea la base descartable con todas las migraciones menos las dos últimas (las "pendientes" del despliegue)
    //y un dato que tiene que sobrevivir.
    protected function setUp(): void
    {
        $datos = EntornoDePrueba::datosBase();
        $this->nombre = 'haylugar_migrar_' . bin2hex(random_bytes(5)) . '_test';
        $dsn = "mysql:host={$datos['host']};port={$datos['port']};charset=utf8mb4";
        $this->servidor = new PDO($dsn, $datos['user'], $datos['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->servidor->exec("CREATE DATABASE `{$this->nombre}` CHARACTER SET utf8mb4");
        $this->db = new PDO($dsn . ";dbname={$this->nombre}", $datos['user'], $datos['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->manager = new Manager(new Config([
            'paths' => ['migrations' => RAIZ . '/db/migrations'],
            'environments' => ['default_migration_table' => 'phinxlog', 'testing' => [
                'adapter' => 'mysql', 'connection' => $this->db, 'name' => $this->nombre, 'charset' => 'utf8mb4',
            ]],
        ]), new ArrayInput([]), new NullOutput());
        $this->versiones = array_map('intval', array_keys($this->manager->getMigrations('testing')));
        sort($this->versiones);
        $this->manager->migrate('testing', $this->versiones[count($this->versiones) - 3]);
        $this->db->exec("INSERT INTO parametros (clave, valor) VALUES ('prueba_despliegue', 'conservar')");
        $this->entorno = array_merge(getenv(), [
            'DB_HOST' => $datos['host'], 'DB_PORT' => $datos['port'], 'DB_USER' => $datos['user'],
            'DB_PASS' => $datos['pass'], 'DB_NAME' => $this->nombre, 'DB_SSL_CA' => '',
        ]);
    }

    //Borra solo la base que creó este test
    protected function tearDown(): void
    {
        if (isset($this->servidor, $this->nombre)) {
            $this->servidor->exec("DROP DATABASE `{$this->nombre}`");
        }
    }

    //Corre el script como lo corre el CI y devuelve [código de salida, lo que imprimió]
    private function migrar(array $cambios = []): array
    {
        $proceso = proc_open([PHP_BINARY, RAIZ . '/scripts/migrar-produccion.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, RAIZ, array_merge($this->entorno, $cambios));
        $salida = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proceso), $salida];
    }

    //Las versiones que figuran en el phinxlog de la base descartable
    private function aplicadas(): array
    {
        $versiones = array_map('intval', $this->db->query('SELECT version FROM phinxlog')->fetchAll(PDO::FETCH_COLUMN));
        sort($versiones);
        return $versiones;
    }

    //Aplica todas las pendientes (no solo una elegida a mano) y no toca los datos que ya estaban
    public function test_AplicaTodasLasPendientesYConservaLosDatos(): void
    {
        // Arrange: faltan las dos últimas
        $this->assertCount(count($this->versiones) - 2, $this->aplicadas());
        // Act
        [$codigo, $salida] = $this->migrar();
        // Assert
        $this->assertSame(0, $codigo, $salida);
        $this->assertSame($this->versiones, $this->aplicadas());
        $this->assertStringContainsString('Base al día', $salida);
        $this->assertSame('conservar', $this->db->query("SELECT valor FROM parametros WHERE clave = 'prueba_despliegue'")->fetchColumn());
    }

    //Desplegar dos veces seguidas no vuelve a aplicar nada ni cambia el historial
    public function test_SinPendientesNoHaceNada(): void
    {
        // Arrange
        $this->assertSame(0, $this->migrar()[0]);
        $antes = $this->db->query('SELECT * FROM phinxlog ORDER BY version')->fetchAll();
        // Act
        [$codigo, $salida] = $this->migrar();
        // Assert
        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('No hay migraciones pendientes', $salida);
        $this->assertEquals($antes, $this->db->query('SELECT * FROM phinxlog ORDER BY version')->fetchAll());
    }

    //Dos PRs con migraciones mergeados en otro orden: la pendiente es más vieja que la última aplicada, y se aplica igual
    public function test_AplicaUnaPendienteMasViejaQueLaUltima(): void
    {
        // Arrange: se aplica la última y queda pendiente la anteúltima
        $ultima = $this->versiones[count($this->versiones) - 1];
        $anteultima = $this->versiones[count($this->versiones) - 2];
        $this->manager->executeMigration('testing', $this->manager->getMigrations('testing')[$ultima]);
        // Act
        [$codigo, $salida] = $this->migrar();
        // Assert
        $this->assertSame(0, $codigo, $salida);
        $this->assertContains($anteultima, $this->aplicadas());
        $this->assertSame($this->versiones, $this->aplicadas());
    }

    //Una base sin historial (DB_NAME equivocado, una base vacía) no se arma desde cero: frena el despliegue
    public function test_NoArmaUnaBaseSinHistorial(): void
    {
        // Arrange
        $this->db->exec('DROP TABLE phinxlog');
        // Act
        [$codigo, $salida] = $this->migrar();
        // Assert
        $this->assertSame(1, $codigo, $salida);
        $this->assertStringContainsString('no tiene historial de migraciones', $salida);
    }

    //Sin DB_NAME no cae en una base por defecto
    public function test_ExigeElNombreDeLaBase(): void
    {
        // Act
        [$codigo, $salida] = $this->migrar(['DB_NAME' => '']);
        // Assert
        $this->assertSame(1, $codigo, $salida);
        $this->assertStringContainsString('Falta configurar DB_NAME', $salida);
    }
}
