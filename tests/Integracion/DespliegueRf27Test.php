<?php

namespace Tests\Integracion;

use PDO;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Soporte\EntornoDePrueba;

// Prueba el pre-deploy real en una base exclusiva y descartable, sin tocar la base compartida ni producción.
final class DespliegueRf27Test extends TestCase
{
    private PDO $servidor;
    private PDO $db;
    private array $entorno;
    private string $nombre;

    // Prepara el esquema anterior a RF-27 y un dato que la migración debe conservar.
    protected function setUp(): void
    {
        $datos = EntornoDePrueba::datosBase();
        $this->nombre = 'haylugar_deploy_' . bin2hex(random_bytes(5)) . '_test';
        $dsn = "mysql:host={$datos['host']};port={$datos['port']};charset=utf8mb4";
        $this->servidor = new PDO($dsn, $datos['user'], $datos['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->servidor->exec("CREATE DATABASE `{$this->nombre}` CHARACTER SET utf8mb4");
        $this->db = new PDO($dsn . ";dbname={$this->nombre}", $datos['user'], $datos['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $manager = new Manager(new Config([
            'paths' => ['migrations' => RAIZ . '/db/migrations'],
            'environments' => ['default_migration_table' => 'phinxlog', 'testing' => [
                'adapter' => 'mysql', 'connection' => $this->db, 'name' => $this->nombre, 'charset' => 'utf8mb4',
            ]],
        ]), new ArrayInput([]), new NullOutput());
        $anteriores = array_filter(array_keys($manager->getMigrations('testing')), fn ($v) => $v < 20261130120000);
        $manager->migrate('testing', max($anteriores));
        $this->db->exec("INSERT INTO parametros (clave, valor) VALUES ('prueba_despliegue', 'conservar')");
        $this->entorno = array_merge(getenv(), [
            'DB_HOST' => $datos['host'], 'DB_PORT' => $datos['port'], 'DB_USER' => $datos['user'],
            'DB_PASS' => $datos['pass'], 'DB_NAME' => $this->nombre, 'DB_SSL_CA' => '',
        ]);
    }

    // Borra únicamente la base creada por este caso.
    protected function tearDown(): void
    {
        if (isset($this->servidor, $this->nombre)) {
            $this->servidor->exec("DROP DATABASE `{$this->nombre}`");
        }
    }

    // Ejecuta el mismo comando de preparación del CI y devuelve código y salida.
    private function ejecutar(array $cambios = []): array
    {
        $proceso = proc_open([PHP_BINARY, RAIZ . '/scripts/preparar-despliegue-rf27.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, RAIZ, array_merge($this->entorno, $cambios));
        $salida = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proceso), $salida];
    }

    // Agrega solamente RF-27 y conserva datos anteriores.
    public function test_AplicaRf27SinModificarLosDatosExistentes(): void
    {
        // Arrange.
        $antes = (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn();
        // Act.
        [$codigo, $salida] = $this->ejecutar();
        // Assert.
        $this->assertSame(0, $codigo, $salida);
        $this->assertSame($antes + 1, (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn());
        $this->assertSame('conservar', $this->db->query("SELECT valor FROM parametros WHERE clave = 'prueba_despliegue'")->fetchColumn());
        $this->db->query('SELECT cambio_de_reserva_id FROM reservas LIMIT 0');
        $this->db->query('SELECT reserva_pago_id FROM cambios_de_fecha LIMIT 0');
    }

    // Repetir un despliegue no vuelve a aplicar la migración ni cambia su historial.
    public function test_SiYaEstaAplicadaSoloVerificaElEsquema(): void
    {
        // Arrange.
        $this->assertSame(0, $this->ejecutar()[0]);
        $antes = $this->db->query('SELECT * FROM phinxlog ORDER BY version')->fetchAll();
        // Act.
        [$codigo, $salida] = $this->ejecutar();
        // Assert.
        $this->assertSame(0, $codigo, $salida);
        $this->assertEquals($antes, $this->db->query('SELECT * FROM phinxlog ORDER BY version')->fetchAll());
    }

    // La única migración anterior permitida limpia parámetros obsoletos sin cambiar el plazo vigente.
    public function test_AplicaLaLimpiezaPreviaDelSaldoSiEstabaPendiente(): void
    {
        // Arrange.
        $this->db->exec('DELETE FROM phinxlog WHERE version = 20261120180000');
        $this->db->exec("INSERT INTO parametros (clave, valor) VALUES
            ('max_recordatorios_cobro', '3'), ('horas_entre_recordatorios', '24')");
        $this->db->exec("INSERT INTO parametros (clave, valor) VALUES ('dias_cobro_saldo', '8')
            ON DUPLICATE KEY UPDATE valor = '8'");
        $antes = (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn();
        // Act.
        [$codigo, $salida] = $this->ejecutar();
        // Assert.
        $this->assertSame(0, $codigo, $salida);
        $this->assertSame($antes + 2, (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn());
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM parametros
            WHERE clave IN ('max_recordatorios_cobro', 'horas_entre_recordatorios')")->fetchColumn());
        $this->assertSame('8', $this->db->query("SELECT valor FROM parametros WHERE clave = 'dias_cobro_saldo'")->fetchColumn());
        $this->assertSame('conservar', $this->db->query("SELECT valor FROM parametros WHERE clave = 'prueba_despliegue'")->fetchColumn());
    }

    // Una base incompleta frena el despliegue sin ejecutar migraciones anteriores a ciegas.
    public function test_NoAplicaMigracionesAnterioresPendientes(): void
    {
        // Arrange.
        $version = $this->db->query('SELECT MIN(version) FROM phinxlog')->fetchColumn();
        $this->db->exec("DELETE FROM phinxlog WHERE version = $version");
        $antes = (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn();
        // Act.
        [$codigo, $salida] = $this->ejecutar();
        // Assert.
        $this->assertSame(1, $codigo, $salida);
        $this->assertStringContainsString('Falta la migración anterior', $salida);
        $this->assertSame($antes, (int) $this->db->query('SELECT COUNT(*) FROM phinxlog')->fetchColumn());
    }

    // No permite caer en una base por defecto si falta su configuración explícita.
    public function test_ExigeElNombreDeBaseExplicito(): void
    {
        // Arrange.
        $cambios = ['DB_NAME' => ''];
        // Act.
        [$codigo, $salida] = $this->ejecutar($cambios);
        // Assert.
        $this->assertSame(1, $codigo, $salida);
        $this->assertStringContainsString('Falta configurar DB_NAME', $salida);
    }
}
