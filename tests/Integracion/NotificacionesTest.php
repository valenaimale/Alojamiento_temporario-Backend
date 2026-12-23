<?php

namespace Tests\Integracion;

use Tests\Soporte\ClienteApi;
use Tests\Soporte\EntornoDePrueba;

//La campanita: las notificaciones que salen de los eventos (App\Validacion\Notificaciones) y las rutas
//GET /notificaciones, GET /notificaciones/sin-leer y POST /notificaciones/leer.
//Usa el verificador y el firmador simulados, como CancelacionTest.
final class NotificacionesTest extends CasoDeIntegracion
{
    private int $unidadId;
    private array $propietario;
    private array $administrador;

    //Antes de cada test: una unidad publicada con administrador, $70.000 por noche y 20 % de seña
    protected function setUp(): void
    {
        $this->propietario = $this->crearPropietarioEnBase();
        $this->administrador = $this->crearAdministradorEnBase();
        $this->unidadId = $this->crearUnidadEnBase($this->propietario['id'], [
            'nombre' => 'Casa Campanita', 'estado_publicacion' => 'publicada', 'capacidad' => 4,
        ]);
        $this->asignarAdministradorEnBase($this->unidadId, $this->administrador['id']);
        $this->agregarFotoEnBase($this->unidadId);
        $this->cargarPreciosEnBase($this->unidadId, $this->fecha('+1 day'), $this->fecha('+90 days'), 70000, $this->propietario['id']);
    }

    //Un hash de transacción válido: el verificador simulado lo confirma
    private function hash(): string
    {
        static $numero = 0;
        $numero++;
        return '0x' . str_pad(dechex($numero) . 'b3', 64, '0', STR_PAD_LEFT);
    }

    //Un huésped con el mail verificado y su sesión iniciada. Devuelve [cliente, usuario].
    private function huesped(): array
    {
        $huesped = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$huesped['id']]);
        return [$this->iniciarSesion($huesped['mail']), $huesped];
    }

    //Reserva 3 noches desde $dias días adelante y paga la seña. Devuelve el id de la reserva.
    private function reservaConfirmada(ClienteApi $cliente, int $dias): int
    {
        $respuesta = $cliente->post('/reservas/crear', [
            'unidad_id' => $this->unidadId, 'ingreso' => $this->fecha("+$dias days"), 'egreso' => $this->fecha('+' . ($dias + 3) . ' days'),
            'personas' => 2, 'acepta_politica' => true,
        ]);
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        $reservaId = $respuesta->json()['reserva']['id'];
        $pago = $cliente->post('/pagos/confirmar', ['reserva_id' => $reservaId, 'tx_hash' => $this->hash(), 'tipo' => 'sena']);
        $this->assertSame(200, $pago->codigo, $pago->cuerpo);
        return $reservaId;
    }

    //Las notificaciones de un usuario como las ve en la campanita (falla si no responde 200)
    private function campanita(ClienteApi $cliente): array
    {
        $respuesta = $cliente->get('/notificaciones');
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        return $respuesta->json();
    }

    //"Del 20/12/2026 al 23/12/2026." para una reserva desde $dias días adelante
    private function fechas(int $dias): string
    {
        $dia = fn (string $fecha) => implode('/', array_reverse(explode('-', $fecha)));
        return 'Del ' . $dia($this->fecha("+$dias days")) . ' al ' . $dia($this->fecha('+' . ($dias + 3) . ' days')) . '.';
    }

    //Sin sesión no hay campanita
    public function testSinSesionNoHayNotificaciones(): void
    {
        $cliente = $this->cliente();

        $codigos = [$cliente->get('/notificaciones')->codigo, $cliente->get('/notificaciones/sin-leer')->codigo, $cliente->post('/notificaciones/leer', [])->codigo];

        $this->assertSame([401, 401, 401], $codigos);
    }

    //Cuando el huésped paga la seña, al propietario y al administrador les llega "Nueva reserva" con el enlace a las
    //reservas de la unidad. Al huésped no: lo hizo él y ya lo vio en pantalla.
    public function testLaSenaPagadaLesAvisaAlPropietarioYAlAdministrador(): void
    {
        [$huesped] = $this->huesped();

        $this->reservaConfirmada($huesped, 30);

        $esperada = [
            'titulo'  => 'Nueva reserva en Casa Campanita',
            'mensaje' => $this->fechas(30) . ' El huésped ya pagó la seña.',
            'enlace'  => "unidades/disponibilidad-unidad.html?id={$this->unidadId}",
            'leida'   => false,
        ];
        foreach ([$this->propietario, $this->administrador] as $usuario) {
            $campanita = $this->campanita($this->iniciarSesion($usuario['mail']));
            $this->assertSame(1, $campanita['sin_leer']);
            $this->assertSame($esperada, array_intersect_key($campanita['notificaciones'][0], $esperada));
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $campanita['notificaciones'][0]['creada_en']);
        }
        $this->assertSame(['notificaciones' => [], 'sin_leer' => 0], $this->campanita($huesped));
    }

    //Si el huésped cancela, le avisa al propietario quién la canceló. Al huésped también le llegan su cancelación y la
    //devolución (aunque lo haya hecho él: es su plata y le queda anotado, igual que en el mail)
    public function testLaCancelacionDelHuespedLeAvisaAlPropietario(): void
    {
        [$huesped] = $this->huesped();
        $reservaId = $this->reservaConfirmada($huesped, 50);

        $huesped->post('/reservas/cancelar', ['reserva_id' => $reservaId]);

        $propietario = $this->campanita($this->iniciarSesion($this->propietario['mail']));
        $this->assertSame(['Se canceló una reserva en Casa Campanita', $this->fechas(50) . ' La canceló el huésped. Esas noches quedaron libres.'],
            [$propietario['notificaciones'][0]['titulo'], $propietario['notificaciones'][0]['mensaje']]);
        $delHuesped = $this->campanita($huesped)['notificaciones'];
        $this->assertSame(['Te devolvimos $ 29.400,00', 'Cancelaste tu reserva en Casa Campanita'], array_column($delHuesped, 'titulo'));
        $this->assertSame($this->fechas(50) . ' Según la política de cancelación se retienen $ 12.600,00. Te devolvemos $ 29.400,00.', $delHuesped[1]['mensaje']);
        $this->assertSame('La devolución de tu reserva cancelada en Casa Campanita ya está en tu billetera.', $delHuesped[0]['mensaje']);
    }

    //La cancelación automática por saldo vencido la hace el sistema: les avisa a todos, y al huésped cuánto le devuelven
    public function testElSaldoVencidoLesAvisaATodos(): void
    {
        [$huesped] = $this->huesped();
        $reservaId = $this->reservaConfirmada($huesped, 50);
        $this->pdo()->prepare('UPDATE reservas SET fecha_cobro = ? WHERE id = ?')->execute([$this->fecha('-1 day'), $reservaId]);

        $this->correrScript('cancelar-saldos-vencidos.php');

        $delHuesped = $this->campanita($huesped)['notificaciones'];
        $this->assertSame(
            ['Te devolvimos $ 12.600,00', 'Cancelamos tu reserva en Casa Campanita'],
            array_column($delHuesped, 'titulo')
        );
        $this->assertSame($this->fechas(50) . ' No se pagó el saldo a tiempo. Te devolvemos $ 12.600,00.', $delHuesped[1]['mensaje']);
        $this->assertSame('reservas/mis-reservas.html', $delHuesped[1]['enlace']);
        $this->assertSame($reservaId, $delHuesped[1]['reserva_id']);
        $propietario = $this->campanita($this->iniciarSesion($this->propietario['mail']))['notificaciones'][0];
        $this->assertSame('Se canceló una reserva en Casa Campanita por saldo impago', $propietario['titulo']);
    }

    //Se marca una como leída, después todas; la de otro usuario "no existe"
    public function testMarcarComoLeidas(): void
    {
        [$huesped] = $this->huesped();
        $this->reservaConfirmada($huesped, 30);
        $this->reservaConfirmada($huesped, 60);
        $propietario = $this->iniciarSesion($this->propietario['mail']);
        [$primera, $segunda] = $this->campanita($propietario)['notificaciones'];

        $deOtro = $huesped->post('/notificaciones/leer', ['id' => $primera['id']]);
        $una = $propietario->post('/notificaciones/leer', ['id' => $primera['id']]);
        $contador = $propietario->get('/notificaciones/sin-leer')->json();
        $todas = $propietario->post('/notificaciones/leer', []);

        $this->assertSame([404, ['error' => 'No encontramos esa notificación']], [$deOtro->codigo, $deOtro->json()]);
        $this->assertSame(['ok' => 'Listo', 'sin_leer' => 1], $una->json());
        $this->assertSame(['sin_leer' => 1], $contador);
        $this->assertSame(['ok' => 'Listo', 'sin_leer' => 0], $todas->json());
        $this->assertSame([true, true], array_column($this->campanita($propietario)['notificaciones'], 'leida'));
        $this->assertNotSame($primera['id'], $segunda['id']);
    }

    //La tarea diaria borra las leídas de más de 90 días y todas las de más de un año
    public function testLaTareaDiariaBorraLasViejas(): void
    {
        $usuarioId = $this->propietario['id'];
        $insertar = $this->pdo()->prepare(
            "INSERT INTO notificaciones (usuario_id, creada_en, titulo, mensaje, leida_en)
             VALUES (?, UTC_TIMESTAMP() - INTERVAL ? DAY, ?, 'm', IF(?, UTC_TIMESTAMP(), NULL))"
        );
        $insertar->execute([$usuarioId, 91, 'leída vieja', 1]);
        $insertar->execute([$usuarioId, 91, 'sin leer de 91 días', 0]);
        $insertar->execute([$usuarioId, 366, 'sin leer de un año', 0]);
        $insertar->execute([$usuarioId, 10, 'leída nueva', 1]);

        [$codigo, $salida] = $this->correrScript('borrar-registros-vencidos.php');

        $this->assertSame(0, $codigo, $salida);
        $quedan = $this->pdo()->prepare('SELECT titulo FROM notificaciones WHERE usuario_id = ? ORDER BY id');
        $quedan->execute([$usuarioId]);
        $this->assertSame(['sin leer de 91 días', 'leída nueva'], $quedan->fetchAll(\PDO::FETCH_COLUMN));
    }

    //Corre un script de scripts/ contra la base de prueba. Devuelve [código de salida, lo que imprimió].
    private function correrScript(string $script): array
    {
        $db = EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'script');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, RAIZ . '/scripts/' . $script], [1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        $salida = stream_get_contents($tuberias[1]);
        $codigo = proc_close($proceso);
        @unlink($errores);
        return [$codigo, $salida];
    }
}
