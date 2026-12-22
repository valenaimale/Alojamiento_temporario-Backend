<?php

namespace Tests\Integracion;

use Tests\Soporte\ClienteApi;
use Tests\Soporte\EntornoDePrueba;

//GET /metricas: las métricas para Prometheus / Grafana Cloud. Se prueba en un segundo servidor con METRICAS_TOKEN
//configurado (el servidor de siempre no lo tiene, y ahí la ruta no existe).
final class MetricasTest extends CasoDeIntegracion
{
    private const TOKEN = 'token-de-prueba-de-metricas';

    //El puerto del segundo servidor, con METRICAS_TOKEN
    private static int $puerto;

    //Levanta el segundo servidor una vez para todos los tests de esta clase
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$puerto = EntornoDePrueba::puerto() + 2;
        EntornoDePrueba::levantarServidor(self::$puerto, ['METRICAS_TOKEN' => self::TOKEN, 'DB_CAPACIDAD_GB' => '8']);
    }

    //Lo apaga al terminar
    public static function tearDownAfterClass(): void
    {
        EntornoDePrueba::detenerServidor(self::$puerto);
        parent::tearDownAfterClass();
    }

    //Sin token, o con uno equivocado, no muestra nada
    public function testSinElTokenDevuelve401(): void
    {
        $this->assertSame(401, $this->clienteConToken()->get('/metricas')->codigo);
        $this->assertSame(401, $this->clienteConToken()->get('/metricas', [], ['Authorization' => 'Bearer otro'])->codigo);
    }

    //Si el servidor no tiene METRICAS_TOKEN, la ruta no existe
    public function testSinMetricasTokenNoExiste(): void
    {
        $this->assertSame(404, $this->cliente()->get('/metricas', [], ['Authorization' => 'Bearer ' . self::TOKEN])->codigo);
    }

    //Con el token: texto de Prometheus con la base arriba, su tamaño y capacidad, y las de negocio
    public function testConElTokenDevuelveLasMetricas(): void
    {
        $respuesta = $this->metricas();

        $this->assertSame(200, $respuesta->codigo);
        $this->assertStringContainsString("haylugar_base_de_datos_arriba 1\n", $respuesta->cuerpo);
        $this->assertMatchesRegularExpression('/^haylugar_base_de_datos_bytes\{parte="tablas"\} \d+$/m', $respuesta->cuerpo);
        $this->assertStringContainsString('haylugar_base_de_datos_capacidad_bytes 8589934592', $respuesta->cuerpo);
        $this->assertMatchesRegularExpression('/^haylugar_reservas_creadas_24h \d+$/m', $respuesta->cuerpo);
        $this->assertMatchesRegularExpression('/^haylugar_devoluciones_pendientes \d+$/m', $respuesta->cuerpo);
        $this->assertMatchesRegularExpression('/^haylugar_base_de_datos_conexiones \d+$/m', $respuesta->cuerpo);
    }

    //Cada pedido suma uno en su ruta y código, y entra en el histograma de duración
    public function testCuentaLosPedidosPorRutaYCodigo(): void
    {
        $antes = $this->valor('haylugar_http_pedidos_total{ruta="GET@/estado",codigo="200"}');

        $this->clienteConToken()->get('/estado');
        $this->clienteConToken()->get('/estado');

        $cuerpo = $this->metricas()->cuerpo;
        $this->assertSame($antes + 2, $this->valor('haylugar_http_pedidos_total{ruta="GET@/estado",codigo="200"}', $cuerpo));
        $this->assertGreaterThanOrEqual(2, $this->valor('haylugar_http_duracion_segundos_count{ruta="GET@/estado"}', $cuerpo));
        $this->assertStringContainsString('haylugar_http_duracion_segundos_bucket{ruta="GET@/estado",le="+Inf"}', $cuerpo);
    }

    //Una ruta que no existe se cuenta como "otra": un robot que prueba rutas al azar no crea miles de series
    public function testUnaRutaInventadaCuentaComoOtra(): void
    {
        $this->clienteConToken()->get('/no-existe-' . bin2hex(random_bytes(4)));

        $cuerpo = $this->metricas()->cuerpo;
        $this->assertStringContainsString('haylugar_http_pedidos_total{ruta="otra",codigo="404"}', $cuerpo);
        $this->assertStringNotContainsString('/no-existe-', $cuerpo);
    }

    //Los crons: cada grupo dice hace cuánto terminó y cuántas tareas fallaron. Una que todavía corre no cuenta
    public function testInformaLosCrons(): void
    {
        $this->pdo()->exec("DELETE FROM corridas_de_tareas WHERE grupo IN ('prueba_ok', 'prueba_corriendo')");
        $this->pdo()->exec(
            "INSERT INTO corridas_de_tareas (corrida, grupo, tarea, empezo_en, termino_en, codigo) VALUES
             ('m1', 'prueba_ok', 'a.php', UTC_TIMESTAMP() - INTERVAL 11 MINUTE, UTC_TIMESTAMP() - INTERVAL 10 MINUTE, 0),
             ('m1', 'prueba_ok', 'b.php', UTC_TIMESTAMP() - INTERVAL 11 MINUTE, UTC_TIMESTAMP() - INTERVAL 10 MINUTE, 1),
             ('m2', 'prueba_corriendo', 'a.php', UTC_TIMESTAMP(), NULL, NULL)"
        );
        try {
            $cuerpo = $this->metricas()->cuerpo;
        } finally {
            $this->pdo()->exec("DELETE FROM corridas_de_tareas WHERE grupo IN ('prueba_ok', 'prueba_corriendo')");
        }

        $this->assertEqualsWithDelta(600, $this->valor('haylugar_cron_segundos_desde_ultima_corrida{grupo="prueba_ok"}', $cuerpo), 30);
        $this->assertSame(1.0, $this->valor('haylugar_cron_tareas_fallidas_1h{grupo="prueba_ok"}', $cuerpo));
        $this->assertStringNotContainsString('prueba_corriendo', $cuerpo);
    }

    // ---------- Ayudas de este test ----------

    //Un cliente del segundo servidor
    private function clienteConToken(): ClienteApi
    {
        return new ClienteApi(EntornoDePrueba::urlApi(self::$puerto));
    }

    //GET /metricas con el token
    private function metricas(): \Tests\Soporte\Respuesta
    {
        return $this->clienteConToken()->get('/metricas', [], ['Authorization' => 'Bearer ' . self::TOKEN]);
    }

    //El valor de una serie en el texto de /metricas (lo pide si no se lo pasan), o 0 si no está
    private function valor(string $serie, ?string $cuerpo = null): float
    {
        $cuerpo ??= $this->metricas()->cuerpo;
        foreach (explode("\n", $cuerpo) as $linea) {
            if (str_starts_with($linea, "$serie ")) {
                return (float) substr($linea, strlen($serie) + 1);
            }
        }
        return 0.0;
    }
}
