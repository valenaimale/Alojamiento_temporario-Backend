<?php

//Dos huéspedes piden las mismas noches al mismo tiempo, cada uno en un servidor distinto (como las dos réplicas de
//Railway) contra la misma base: tiene que quedar una sola reserva. Al correr, muestra en la consola la base usada,
//cuándo salió y volvió cada pedido (hora con milésimas), cuánto tardó, quién reservó y cuánto se pisaron los pedidos.

namespace Tests\Integracion;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Tests\Soporte\Datos;
use Tests\Soporte\EntornoDePrueba;

final class ReservasSimultaneasTest extends CasoDeIntegracion
{
    //Arma la escena, dispara los dos pedidos juntos, muestra los tiempos y comprueba que se guardó una sola reserva
    public function testDosHuespedesReservanLasMismasNochesYSeGuardaUnaSolaReserva(): void
    {
        $propietario = $this->crearPropietarioEnBase();
        $unidad = $this->crearUnidadEnBase($propietario['id'], ['estado_publicacion' => 'publicada', 'capacidad' => 4]);
        $this->agregarFotoEnBase($unidad);
        $ingreso = $this->fecha('+10 days');
        $egreso = $this->fecha('+13 days');
        $this->cargarPreciosEnBase($unidad, $ingreso, $egreso, 70000, $propietario['id']);
        $reserva = ['unidad_id' => $unidad, 'ingreso' => $ingreso, 'egreso' => $egreso, 'personas' => 2, 'acepta_politica' => true];

        // php -S atiende de a una solicitud. Dos servidores comparten MySQL para que puedan competir de verdad.
        $puerto = EntornoDePrueba::puerto();
        $segundoPuerto = $puerto + 1;
        EntornoDePrueba::levantarServidor($segundoPuerto);
        $tiempos = [];
        try {
            $handler = HandlerStack::create(new CurlMultiHandler());
            $clientes = [];
            $datos = [];
            foreach ([$puerto, $segundoPuerto] as $puertoApi) {
                $huesped = $this->crearUsuarioEnBase('huesped');
                $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$huesped['id']]);
                $cliente = new Client([
                    'base_uri' => EntornoDePrueba::urlApi($puertoApi), 'handler' => $handler,
                    'cookies' => true, 'http_errors' => false, 'timeout' => 15,
                ]);
                $login = $cliente->post('/iniciar-sesion', ['json' => ['mail' => $huesped['mail'], 'contrasenia' => Datos::CONTRASENIA]]);
                $this->assertSame(200, $login->getStatusCode());
                $clientes[$huesped['id']] = $cliente;
                $datos[$huesped['id']] = ['mail' => $huesped['mail'], 'puerto' => $puertoApi];
            }

            //Salida: la primera vez que curl informa progreso (ya empezó a mandar el pedido). Llegada: cuando entran los
            //encabezados de la respuesta. Las dos se toman en el momento, mientras curl trabaja con los dos pedidos a la vez.
            $pedidos = [];
            foreach ($clientes as $huespedId => $cliente) {
                $tiempos[$huespedId] = ['salida' => null, 'llegada' => null];
                $pedidos[$huespedId] = $cliente->postAsync('/reservas/crear', [
                    'json' => $reserva,
                    'progress' => function () use (&$tiempos, $huespedId): void {
                        $tiempos[$huespedId]['salida'] ??= microtime(true);
                    },
                    'on_headers' => function () use (&$tiempos, $huespedId): void {
                        $tiempos[$huespedId]['llegada'] = microtime(true);
                    },
                ]);
            }
            $respuestas = Utils::unwrap($pedidos);
        } finally {
            EntornoDePrueba::detenerServidor($segundoPuerto);
        }

        $codigos = [];
        foreach ($respuestas as $huespedId => $respuesta) {
            $codigos[$huespedId] = $respuesta->getStatusCode();
        }
        $this->mostrarInforme($unidad, $ingreso, $egreso, $datos, $tiempos, $respuestas);

        $this->assertEqualsCanonicalizing([201, 409], array_values($codigos));
        $ganador = array_search(201, $codigos, true);
        $reservaCreada = json_decode((string) $respuestas[$ganador]->getBody(), true, 512, JSON_THROW_ON_ERROR)['reserva'];
        $consulta = $this->pdo()->prepare('SELECT id, huesped_id FROM reservas WHERE unidad_id = ?');
        $consulta->execute([$unidad]);
        $filas = $consulta->fetchAll();
        $this->assertCount(1, $filas);
        $this->assertSame($ganador, (int) $filas[0]['huesped_id']);
        $this->assertSame((int) $reservaCreada['id'], (int) $filas[0]['id']);
    }

    //Escribe el informe por STDERR (así PHPUnit no lo toma como salida inesperada del test) y en hora de Argentina
    private function mostrarInforme(int $unidad, string $ingreso, string $egreso, array $datos, array $tiempos, array $respuestas): void
    {
        $db = EntornoDePrueba::datosBase();
        $motor = $this->pdo()->query('SELECT VERSION() AS version, @@transaction_isolation AS aislamiento')->fetch();
        $consulta = $this->pdo()->prepare('SELECT COUNT(*) FROM reservas WHERE unidad_id = ?');
        $consulta->execute([$unidad]);
        $guardadas = (int) $consulta->fetchColumn();

        $lineas = [
            '',
            '=== Reservas simultáneas: lo que pasó ===',
            "Base de datos:   {$db['name']} en {$db['host']}:{$db['port']} (MySQL {$motor['version']}, aislamiento {$motor['aislamiento']})",
            "Servidores:      " . implode(' y ', array_map(fn (array $d): string => 'localhost:' . $d['puerto'], $datos)) . ' (los dos contra esa misma base)',
            "Pedido:          POST /reservas/crear, unidad $unidad, del $ingreso al $egreso (mismas noches para los dos)",
            '',
        ];
        foreach ($datos as $huespedId => $d) {
            $t = isset($tiempos[$huespedId]['salida'], $tiempos[$huespedId]['llegada']) ? $tiempos[$huespedId] : null;
            $respuesta = $respuestas[$huespedId];
            $cuerpo = json_decode((string) $respuesta->getBody(), true) ?? [];
            $resultado = $respuesta->getStatusCode() === 201
                ? 'RESERVÓ (reserva ' . ($cuerpo['reserva']['id'] ?? '?') . ')'
                : 'rechazado: ' . ($cuerpo['error'] ?? 'sin mensaje');
            $lineas[] = sprintf('Huésped %d (%s), servidor :%d', $huespedId, $d['mail'], $d['puerto']);
            $lineas[] = $t === null ? '  sin tiempos medidos' : sprintf(
                '  salió %s  ·  volvió %s  ·  tardó %d ms',
                $this->hora($t['salida']), $this->hora($t['llegada']), (int) round(($t['llegada'] - $t['salida']) * 1000)
            );
            $lineas[] = sprintf('  respuesta %d: %s', $respuesta->getStatusCode(), $resultado);
        }

        $tiempos = array_filter($tiempos, fn (array $t): bool => $t['salida'] !== null && $t['llegada'] !== null);
        if (count($tiempos) === 2) {
            [$a, $b] = array_values($tiempos);
            $entreSalidas = abs($a['salida'] - $b['salida']) * 1000;
            $juntos = (min($a['llegada'], $b['llegada']) - max($a['salida'], $b['salida'])) * 1000;
            $lineas[] = '';
            $lineas[] = sprintf('Entre una salida y la otra: %.1f ms', $entreSalidas);
            $lineas[] = $juntos > 0
                ? sprintf('Los dos pedidos estuvieron abiertos a la vez durante %d ms: fueron simultáneos.', (int) round($juntos))
                : 'Los pedidos NO se pisaron: uno terminó antes de que saliera el otro.';
            $codigos = array_map(fn ($r): int => $r->getStatusCode(), $respuestas);
            $ganador = array_search(201, $codigos, true);
            $perdedor = array_search(409, $codigos, true);
            if ($ganador !== false && $perdedor !== false && isset($tiempos[$ganador], $tiempos[$perdedor])) {
                $diferencia = (int) round(($tiempos[$perdedor]['llegada'] - $tiempos[$ganador]['llegada']) * 1000);
                $lineas[] = $diferencia >= 0
                    ? "El rechazado volvió $diferencia ms después del que reservó: esperó a que se liberara la unidad y recién ahí vio las noches ocupadas."
                    : 'El rechazado volvió ' . -$diferencia . ' ms antes que el que reservó (las respuestas pueden salir en cualquier orden).';
            }
        }
        $lineas[] = "Reservas guardadas para esa unidad: $guardadas";
        $lineas[] = '';
        fwrite(STDERR, implode(PHP_EOL, $lineas) . PHP_EOL);
    }

    //Un instante (segundos desde 1970, con decimales) como fecha y hora de Argentina con milésimas
    private function hora(float $instante): string
    {
        return \DateTime::createFromFormat('U.u', sprintf('%.6F', $instante))
            ->setTimezone(new \DateTimeZone('America/Argentina/Buenos_Aires'))
            ->format('d/m/Y H:i:s.v');
    }
}
