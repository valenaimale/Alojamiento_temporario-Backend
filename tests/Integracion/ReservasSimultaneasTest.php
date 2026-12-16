<?php

namespace Tests\Integracion;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Tests\Soporte\Datos;
use Tests\Soporte\EntornoDePrueba;

final class ReservasSimultaneasTest extends CasoDeIntegracion
{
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
        try {
            $handler = HandlerStack::create(new CurlMultiHandler());
            $clientes = [];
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
            }

            $pedidos = [];
            foreach ($clientes as $huespedId => $cliente) {
                $pedidos[$huespedId] = $cliente->postAsync('/reservas/crear', ['json' => $reserva]);
            }
            $respuestas = Utils::unwrap($pedidos);
        } finally {
            EntornoDePrueba::detenerServidor($segundoPuerto);
        }

        $codigos = [];
        foreach ($respuestas as $huespedId => $respuesta) {
            $codigos[$huespedId] = $respuesta->getStatusCode();
        }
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
}
