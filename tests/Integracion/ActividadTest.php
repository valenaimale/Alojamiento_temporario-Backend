<?php

namespace Tests\Integracion;

use Tests\Soporte\ClienteApi;
use Tests\Soporte\Datos;
use Tests\Soporte\EntornoDePrueba;

//El registro de eventos (App\Log\Evento) y la pantalla Actividad del backoffice (GET /backoffice/actividad):
//qué se anota, quién aparece como autor, los filtros, que un evento nunca sobrevive a una operación que se volvió
//atrás y que la tarea diaria borra los de más de un año. La historia de las cancelaciones (también la automática por
//saldo vencido) se prueba en CancelacionTest.
final class ActividadTest extends CasoDeIntegracion
{
    //Un backoffice con la sesión iniciada. Devuelve [cliente, usuario].
    private function backoffice(): array
    {
        $usuario = $this->crearUsuarioEnBase('backoffice', ['nombre' => 'Bea Backoffice']);
        return [$this->iniciarSesion($usuario['mail']), $usuario];
    }

    //Los eventos que ve el backoffice con esos filtros (falla si no responde 200)
    private function actividad(ClienteApi $backoffice, array $filtros = []): array
    {
        $respuesta = $backoffice->get('/backoffice/actividad', $filtros);
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        return $respuesta->json();
    }

    //Corre código PHP en un proceso aparte, contra la base de prueba (en el proceso del test, Conexion apunta a la
    //base de desarrollo). Devuelve [código de salida, lo que imprimió].
    private function correr(array $comando): array
    {
        $db = EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'actividad');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, ...$comando], [1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        $salida = stream_get_contents($tuberias[1]);
        $codigo = proc_close($proceso);
        @unlink($errores);
        return [$codigo, $salida];
    }

    //Solo el backoffice ve la actividad: sin sesión 401, con otro rol 403
    public function testSoloElBackofficeVeLaActividad(): void
    {
        [$huesped] = $this->registrar();

        $this->assertSame(401, $this->cliente()->get('/backoffice/actividad')->codigo);
        $this->assertSame(403, $huesped->get('/backoffice/actividad')->codigo);
    }

    //Crear la cuenta, entrar y equivocarse la contraseña quedan anotados. El intento con un mail sin cuenta se anota
    //sin usuario y sin guardar el mail escrito.
    public function testLaCuentaYLosIniciosDeSesionQuedanAnotados(): void
    {
        [, $datos, $usuario] = $this->registrar();
        $this->iniciarSesion($datos['mail']);
        $this->cliente()->post('/iniciar-sesion', ['mail' => $datos['mail'], 'contrasenia' => 'otra-contraseña']);
        $mailSinCuenta = Datos::mail();
        $this->cliente()->post('/iniciar-sesion', ['mail' => $mailSinCuenta, 'contrasenia' => 'cualquiera1']);
        [$backoffice] = $this->backoffice();

        $deLaCuenta = $this->actividad($backoffice, ['usuario_id' => $usuario['id']])['eventos'];

        //del más nuevo al más viejo
        $this->assertSame(
            [['cuenta.inicio_sesion_fallido', 'anonimo'], ['cuenta.inicio_sesion', 'huesped'], ['cuenta.creada', 'anonimo']],
            array_map(fn ($e) => [$e['tipo'], $e['actor_rol']], $deLaCuenta)
        );
        $this->assertSame(['id' => $usuario['id'], 'nombre' => $datos['nombre'], 'rol' => 'huesped'], $deLaCuenta[1]['actor']);
        $this->assertSame(['motivo' => 'contraseña incorrecta'], $deLaCuenta[0]['detalle']);
        $this->assertSame('Inicio de sesión fallido', $deLaCuenta[0]['titulo']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $deLaCuenta[0]['request_id']);//el de los logs de Railway

        $fallidos = $this->actividad($backoffice, ['tipo' => 'cuenta.inicio_sesion_fallido']);
        $sinCuenta = $fallidos['eventos'][0];
        $this->assertSame([null, null, ['motivo' => 'mail sin cuenta']], [$sinCuenta['usuario'], $sinCuenta['actor'], $sinCuenta['detalle']]);
        $this->assertStringNotContainsString($mailSinCuenta, json_encode($fallidos));
    }

    //Lo que hace el backoffice aparece con su nombre; el usuario afectado, con el suyo
    public function testElBackofficeApareceComoAutor(): void
    {
        [, $datos, $usuario] = $this->registrar();
        [$backoffice, $bea] = $this->backoffice();

        $backoffice->post('/backoffice/usuario/estado', ['id' => $usuario['id'], 'activo' => false]);

        $evento = $this->actividad($backoffice, ['usuario_id' => $usuario['id']])['eventos'][0];
        $this->assertSame('cuenta.deshabilitada', $evento['tipo']);
        $this->assertSame(['id' => $bea['id'], 'nombre' => 'Bea Backoffice', 'rol' => 'backoffice'], $evento['actor']);
        $this->assertSame(['id' => $usuario['id'], 'nombre' => $datos['nombre'], 'mail' => $datos['mail']], $evento['usuario']);
        //el filtro por usuario trae también lo que hizo él (el backoffice)
        $this->assertSame('cuenta.deshabilitada', $this->actividad($backoffice, ['usuario_id' => $bea['id']])['eventos'][0]['tipo']);
    }

    //Publicar y reservar quedan anotados con la unidad; se filtra por reserva, por tipo y por días (de Argentina)
    public function testFiltraPorReservaPorTipoYPorDia(): void
    {
        $propietario = $this->crearPropietarioEnBase();
        $unidadId = $this->crearUnidadEnBase($propietario['id'], ['nombre' => 'Casa Actividad', 'capacidad' => 4]);
        $this->cargarPreciosParaPublicarEnBase($unidadId, $propietario['id']);
        $this->agregarFotoEnBase($unidadId);
        $this->ubicarEnBase($unidadId);
        $this->assertSame(200, $this->iniciarSesion($propietario['mail'])->post('/unidades/publicar', ['unidad_id' => $unidadId])->codigo);
        $huesped = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$huesped['id']]);
        $reserva = $this->iniciarSesion($huesped['mail'])->post('/reservas/crear', [
            'unidad_id' => $unidadId, 'ingreso' => $this->fecha('+20 days'), 'egreso' => $this->fecha('+22 days'),
            'personas' => 2, 'acepta_politica' => true,
        ]);
        $this->assertSame(201, $reserva->codigo, $reserva->cuerpo);
        $reservaId = $reserva->json()['reserva']['id'];
        [$backoffice] = $this->backoffice();

        $deLaReserva = $this->actividad($backoffice, ['reserva_id' => $reservaId]);
        $publicada = $this->pdo()->query("SELECT actor_rol FROM eventos WHERE tipo = 'unidad.publicada' AND unidad_id = $unidadId")->fetchAll();

        $this->assertSame([['actor_rol' => 'propietario']], $publicada);
        $this->assertSame(1, $deLaReserva['total']);
        $creada = $deLaReserva['eventos'][0];
        $this->assertSame(['reserva.creada', 'Reserva creada', $reservaId], [$creada['tipo'], $creada['titulo'], $creada['reserva_id']]);
        $this->assertSame(['id' => $unidadId, 'nombre' => 'Casa Actividad'], $creada['unidad']);//sale de la reserva
        $this->assertSame([$this->fecha('+20 days'), $this->fecha('+22 days'), '140000.00'],
            [$creada['detalle']['ingreso'], $creada['detalle']['egreso'], $creada['detalle']['importe_total']]);
        $this->assertSame(1, $this->actividad($backoffice, ['reserva_id' => $reservaId, 'tipo' => 'reserva.creada'])['total']);
        $this->assertSame(0, $this->actividad($backoffice, ['reserva_id' => $reservaId, 'tipo' => 'reserva.cancelada'])['total']);
        $this->assertSame(1, $this->actividad($backoffice, ['reserva_id' => $reservaId, 'desde' => $this->fecha(), 'hasta' => $this->fecha()])['total']);
        $this->assertSame(0, $this->actividad($backoffice, ['reserva_id' => $reservaId, 'desde' => $this->fecha('+1 day')])['total']);
        $this->assertSame(0, $this->actividad($backoffice, ['reserva_id' => $reservaId, 'hasta' => $this->fecha('-1 day')])['total']);
        $this->assertContains(['tipo' => 'reserva.cancelada_por_saldo_vencido', 'titulo' => 'Cancelada por saldo vencido'], $deLaReserva['tipos']);
    }

    //Una fecha que no existe, o "desde" después de "hasta", es un 422
    public function testRechazaFechasInvalidas(): void
    {
        [$backoffice] = $this->backoffice();

        $mala = $backoffice->get('/backoffice/actividad', ['desde' => '2026-02-30']);
        $alReves = $backoffice->get('/backoffice/actividad', ['desde' => '2026-12-10', 'hasta' => '2026-12-09']);

        $this->assertSame([422, ['error' => 'Elegí una fecha válida']], [$mala->codigo, $mala->json()]);
        $this->assertSame([422, ['error' => 'La fecha "desde" tiene que ser anterior o igual a "hasta"']], [$alReves->codigo, $alReves->json()]);
    }

    //Un evento anotado dentro de una transacción que se vuelve atrás no queda; fuera de una petición, el autor es el sistema
    public function testSiLaOperacionSeVuelveAtrasElEventoTambien(): void
    {
        $codigo = 'require "vendor/autoload.php";'
            . 'try { App\Database\Conexion::enTransaccion(function () {'
            . '    App\Log\Evento::registrar("reserva.creada", ["reserva_id" => 990001]);'
            . '    throw new RuntimeException("falló algo después");'
            . '}); } catch (RuntimeException $e) {}'
            . 'App\Log\Evento::registrar("reserva.creada", ["reserva_id" => 990002]);';

        [$salida] = $this->correr(['-r', $codigo]);

        $this->assertSame(0, $salida);
        $this->assertSame([], $this->eventosDeLaReserva(990001));
        $this->assertSame([['reserva.creada', 'sistema']], $this->eventosDeLaReserva(990002));
    }

    //La tarea diaria borra los eventos de más de un año y deja los demás
    public function testLaTareaDiariaBorraLosEventosDeMasDeUnAnio(): void
    {
        $insertar = $this->pdo()->prepare(
            "INSERT INTO eventos (creado_en, tipo, actor_rol, reserva_id) VALUES (UTC_TIMESTAMP() - INTERVAL ? DAY, 'reserva.creada', 'sistema', ?)"
        );
        $insertar->execute([366, 990101]);
        $insertar->execute([364, 990102]);

        [$codigo, $salida] = $this->correr([RAIZ . '/scripts/borrar-registros-vencidos.php']);

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('Eventos de más de un año borrados:', $salida);
        $this->assertSame([], $this->eventosDeLaReserva(990101));
        $this->assertSame([['reserva.creada', 'sistema']], $this->eventosDeLaReserva(990102));
    }
}
