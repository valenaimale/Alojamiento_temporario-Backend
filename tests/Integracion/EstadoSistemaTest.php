<?php

namespace Tests\Integracion;

use Tests\Soporte\EntornoDePrueba;

//Observabilidad: la pantalla "Estado del sistema" del backoffice (GET /backoffice/estado-sistema), cómo las tareas
//programadas anotan cada corrida (App\Validacion\CorridaDeTareas) y que la tarea diaria borra las de más de 30 días.
final class EstadoSistemaTest extends CasoDeIntegracion
{
    //Un backoffice con la sesión iniciada
    private function backoffice()
    {
        return $this->iniciarSesion($this->crearUsuarioEnBase('backoffice')['mail']);
    }

    //Anota una tarea de una corrida a mano, empezada hace $minutos minutos
    private function anotarCorrida(string $corrida, string $grupo, string $tarea, int $minutos, ?int $codigo, string $salida = ''): void
    {
        $this->pdo()->prepare(
            'INSERT INTO corridas_de_tareas (corrida, grupo, tarea, empezo_en, termino_en, duracion_ms, codigo, salida)
             VALUES (?, ?, ?, UTC_TIMESTAMP() - INTERVAL ? MINUTE, IF(? IS NULL, NULL, UTC_TIMESTAMP()), IF(? IS NULL, NULL, 120), ?, ?)'
        )->execute([$corrida, $grupo, $tarea, $minutos, $codigo, $codigo, $codigo, $salida]);
    }

    //Corre código PHP en un proceso aparte, contra la base de prueba (en el proceso del test, Conexion apunta a la
    //base de desarrollo). Devuelve [código de salida, lo que imprimió].
    private function correr(array $comando): array
    {
        $db = EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'estado');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, ...$comando], [1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        $salida = stream_get_contents($tuberias[1]);
        $codigo = proc_close($proceso);
        @unlink($errores);
        return [$codigo, $salida];
    }

    //Solo el backoffice ve el estado del sistema: sin sesión 401, con otro rol 403
    public function testSoloElBackofficeVeElEstado(): void
    {
        [$huesped] = $this->registrar();

        $this->assertSame(401, $this->cliente()->get('/backoffice/estado-sistema')->codigo);
        $this->assertSame(403, $huesped->get('/backoffice/estado-sistema')->codigo);
    }

    //Muestra la API, la base, la última corrida de cada grupo con sus tareas y las fallas con lo que imprimieron
    public function testMuestraLaUltimaCorridaYLasFallas(): void
    {
        $this->anotarCorrida('aaaa000000000001', 'frecuentes', 'marcar-expiradas.php', 5, 0);
        $this->anotarCorrida('aaaa000000000001', 'frecuentes', 'pagar-liquidaciones.php', 5, 1, "Error: la red no responde\n");
        $this->anotarCorrida('aaaa000000000002', 'diarias', 'enviar-recordatorios.php', 27 * 60, 0);

        $respuesta = $this->backoffice()->get('/backoffice/estado-sistema');

        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $datos = $respuesta->json();
        $this->assertSame('ok', $datos['base_de_datos']['estado']);
        $this->assertIsNumeric($datos['base_de_datos']['latencia_ms']);
        $this->assertSame('archivos', $datos['api']['sesiones']);
        $this->assertArrayHasKey('version', $datos['api']);

        [$frecuentes, $diarias] = $datos['tareas'];
        $this->assertSame('frecuentes', $frecuentes['grupo']);
        $this->assertFalse($frecuentes['atrasado']);
        $this->assertSame(
            [['marcar-expiradas.php', 'ok'], ['pagar-liquidaciones.php', 'error']],
            array_map(fn ($t) => [$t['tarea'], $t['resultado']], $frecuentes['tareas'])
        );
        $this->assertSame(['pagar-liquidaciones.php', 1, "Error: la red no responde\n"], [
            $frecuentes['fallas_24h'][0]['tarea'], $frecuentes['fallas_24h'][0]['codigo'], $frecuentes['fallas_24h'][0]['salida'],
        ]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $frecuentes['ultima_corrida']);

        //la diaria no corre hace 27 horas: está atrasada
        $this->assertSame('diarias', $diarias['grupo']);
        $this->assertTrue($diarias['atrasado']);
        $this->assertGreaterThanOrEqual(27 * 60, $diarias['hace_minutos']);

        foreach (['reservas_esperando_sena', 'devoluciones_pendientes', 'liquidaciones_sin_pagar', 'calendarios_con_error',
                  'eventos_24h', 'inicios_sesion_fallidos_24h'] as $contador) {
            $this->assertIsInt($datos['negocio'][$contador], $contador);
        }
    }

    //Una tarea que todavía no terminó se muestra "corriendo"
    public function testUnaTareaSinTerminarFiguraCorriendo(): void
    {
        $this->anotarCorrida('bbbb000000000001', 'frecuentes', 'sincronizar-calendarios.php', 1, null);

        $frecuentes = $this->backoffice()->get('/backoffice/estado-sistema')->json()['tareas'][0];

        $this->assertSame([['sincronizar-calendarios.php', 'corriendo', null]], array_map(
            fn ($t) => [$t['tarea'], $t['resultado'], $t['codigo']], $frecuentes['tareas']
        ));
    }

    //CorridaDeTareas corre cada script, anota cómo terminó y lo que imprimió, y sigue aunque uno falle
    public function testLasTareasProgramadasAnotanCadaCorrida(): void
    {
        $carpeta = sys_get_temp_dir() . '/tareas-' . bin2hex(random_bytes(4));
        mkdir($carpeta);
        file_put_contents("$carpeta/anda.php", '<?php echo "Todo bien: " . ($argv[1] ?? "") . "\n";');
        file_put_contents("$carpeta/falla.php", '<?php echo "Se rompió algo\n"; exit(3);');
        $grupo = 'prueba' . random_int(1000, 9999);
        $codigoPhp = 'require "vendor/autoload.php";'
            . '$f = App\Validacion\CorridaDeTareas::correr($argv[1], [["falla.php", []], ["anda.php", ["--guardar"]]], $argv[2]);'
            . 'echo "FALLARON=" . implode(",", $f) . "\n";';

        try {
            [$codigo, $salida] = $this->correr(['-r', $codigoPhp, $grupo, $carpeta]);
        } finally {
            array_map('unlink', glob("$carpeta/*.php"));
            rmdir($carpeta);
        }

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString("Todo bien: --guardar\n", $salida);//lo que imprime sigue saliendo por la consola
        $this->assertStringContainsString('FALLARON=falla.php (código 3)', $salida);

        $consulta = $this->pdo()->prepare('SELECT corrida, tarea, codigo, salida, termino_en IS NOT NULL AS termino FROM corridas_de_tareas WHERE grupo = ? ORDER BY id');
        $consulta->execute([$grupo]);
        $filas = $consulta->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            [['falla.php', 3, "Se rompió algo\n", 1], ['anda.php', 0, "Todo bien: --guardar\n", 1]],
            array_map(fn ($f) => [$f['tarea'], (int) $f['codigo'], $f['salida'], (int) $f['termino']], $filas)
        );
        $this->assertSame($filas[0]['corrida'], $filas[1]['corrida']);//las dos son de la misma corrida
        $this->pdo()->prepare('DELETE FROM corridas_de_tareas WHERE grupo = ?')->execute([$grupo]);
    }

    //La tarea diaria borra las corridas de más de 30 días y deja las demás
    public function testLaTareaDiariaBorraLasCorridasViejas(): void
    {
        $this->anotarCorrida('cccc000000000001', 'viejas', 'vieja.php', 31 * 24 * 60, 0);
        $this->anotarCorrida('cccc000000000002', 'viejas', 'nueva.php', 29 * 24 * 60, 0);

        [$codigo, $salida] = $this->correr([RAIZ . '/scripts/borrar-registros-vencidos.php']);

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('Corridas de tareas de más de 30 días borradas:', $salida);
        $quedan = $this->pdo()->query("SELECT tarea FROM corridas_de_tareas WHERE grupo = 'viejas'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['nueva.php'], $quedan);
        $this->pdo()->exec("DELETE FROM corridas_de_tareas WHERE grupo = 'viejas'");
    }
}
