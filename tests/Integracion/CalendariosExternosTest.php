<?php

namespace Tests\Integracion;

//Sincronizar la agenda con Booking y Airbnb (US3.5, RF-16): el propietario carga el enlace iCal de cada
//plataforma y las tareas frecuentes bloquean acá las noches que allá están ocupadas.
//
//Acá se prueba la parte que pasa por la API: cargar, listar y borrar calendarios, con sus permisos. Leer el
//calendario en sí (qué noches ocupa cada evento y qué cambió desde la última vez) se prueba sin red ni base en
//Tests\Unitarios\CalendarioICalTest: estos tests no salen a internet.
final class CalendariosExternosTest extends CasoDeIntegracion
{
    private const ICAL_BOOKING = 'https://ical.booking.com/v1/export?t=0c6f8a1e-1234-5678-9abc-def012345678';
    private const ICAL_AIRBNB = 'https://www.airbnb.com/calendar/ical/12345678.ics?s=abcdef0123456789';

    //El propietario carga el calendario que le da la otra plataforma y lo ve en su lista, todavía sin sincronizar
    public function testElPropietarioCargaUnCalendarioYLoVeEnSuLista(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();

        $respuesta = $cliente->post('/unidades/calendarios/agregar', [
            'unidad_id' => $unidadId, 'nombre' => 'Booking', 'url' => self::ICAL_BOOKING,
        ]);

        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        $calendario = $respuesta->json()['calendario'];
        $this->assertSame('Booking', $calendario['nombre']);
        $this->assertSame(self::ICAL_BOOKING, $calendario['url']);
        $this->assertNull($calendario['ultima_sincronizacion']);//lo sincroniza el cron, no el alta
        $this->assertNull($calendario['ultimo_error']);
        $this->assertSame(0, $calendario['noches_bloqueadas']);

        $lista = $cliente->get('/unidades/calendarios', ['id' => $unidadId]);
        $this->assertSame(200, $lista->codigo, $lista->cuerpo);
        $this->assertSame(['Booking'], array_column($lista->json()['calendarios'], 'nombre'));
    }

    //El enlace tiene que ser una dirección http o https de afuera: el servidor es el que la va a pedir
    public function testRechazaEnlacesQueNoSonUnCalendarioDeAfuera(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();

        foreach (['', 'no-es-una-url', 'file:///etc/passwd', 'ftp://booking.com/cal.ics', 'http://localhost/cal.ics',
                  'http://127.0.0.1:8089/cal.ics', 'http://192.168.0.10/cal.ics'] as $url) {
            $respuesta = $cliente->post('/unidades/calendarios/agregar', [
                'unidad_id' => $unidadId, 'nombre' => 'Booking', 'url' => $url,
            ]);
            $this->assertSame(422, $respuesta->codigo, "Aceptó $url: {$respuesta->cuerpo}");
        }

        //y sin nombre tampoco
        $this->assertSame(422, $cliente->post('/unidades/calendarios/agregar', [
            'unidad_id' => $unidadId, 'nombre' => '  ', 'url' => self::ICAL_BOOKING,
        ])->codigo);
    }

    //El mismo enlace no se carga dos veces: duplicaría los bloqueos de las mismas noches
    public function testNoSeCargaDosVecesElMismoCalendario(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_BOOKING);

        $repetido = $cliente->post('/unidades/calendarios/agregar', [
            'unidad_id' => $unidadId, 'nombre' => 'Booking otra vez', 'url' => self::ICAL_BOOKING,
        ]);

        $this->assertSame(409, $repetido->codigo, $repetido->cuerpo);
        $this->assertStringContainsString('ya está cargado', $repetido->json()['error']);
    }

    //Al borrar el calendario se van las noches que había bloqueado: son suyas y sin él no se vuelven a sincronizar.
    //Las que cargó una persona a mano se quedan.
    public function testBorrarElCalendarioLiberaSoloLasNochesQueHabiaBloqueadoEl(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Airbnb', self::ICAL_AIRBNB);
        $delCalendario = $this->bloqueoEnBase($unidadId, '2027-03-10', '2027-03-14', $calendarioId);
        $aMano = $this->bloqueoEnBase($unidadId, '2027-04-01', '2027-04-03', null);

        $respuesta = $cliente->post('/unidades/calendarios/borrar', ['calendario_id' => $calendarioId]);

        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertFalse($this->existeBloqueo($delCalendario));
        $this->assertTrue($this->existeBloqueo($aMano));
        $this->assertSame([], $cliente->get('/unidades/calendarios', ['id' => $unidadId])->json()['calendarios']);
    }

    //Un bloqueo que vino de un calendario no se libera a mano: la próxima sincronización lo volvería a poner
    public function testNoSeLiberaAManoUnBloqueoQueVieneDeUnCalendario(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_BOOKING);
        $bloqueoId = $this->bloqueoEnBase($unidadId, '2027-03-10', '2027-03-14', $calendarioId);

        $respuesta = $cliente->post('/unidades/bloqueos/liberar', ['unidad_id' => $unidadId, 'bloqueo_id' => $bloqueoId]);

        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertStringContainsString('calendario externo', $respuesta->json()['error']);
        $this->assertTrue($this->existeBloqueo($bloqueoId));

        //y en el listado se ve de qué calendario viene, para poder decírselo al propietario
        $bloqueos = $cliente->get('/unidades/bloqueos', ['id' => $unidadId])->json()['bloqueos'];
        $this->assertSame('Booking', $bloqueos[0]['calendario']);
    }

    //Los calendarios son de la unidad: otro propietario no los ve, no los carga y no los borra
    public function testNadieMasManejaLosCalendariosDeOtraUnidad(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_BOOKING);
        [$otro] = $this->unidadDePropietario();

        $this->assertSame(404, $otro->get('/unidades/calendarios', ['id' => $unidadId])->codigo);
        $this->assertSame(404, $otro->post('/unidades/calendarios/agregar', [
            'unidad_id' => $unidadId, 'nombre' => 'Mío', 'url' => self::ICAL_AIRBNB,
        ])->codigo);
        $this->assertSame(404, $otro->post('/unidades/calendarios/borrar', ['calendario_id' => $calendarioId])->codigo);
        $this->assertSame(401, $this->cliente()->get('/unidades/calendarios', ['id' => $unidadId])->codigo);
    }

    // ---------- ayudas ----------

    //Un propietario con una unidad suya, listo para cargarle calendarios
    private function unidadDePropietario(): array
    {
        [$cliente, , $usuario] = $this->registrar('propietario');
        $unidadId = $this->crearUnidadEnBase((int) $usuario['id']);
        return [$cliente, $unidadId];
    }

    private function agregar($cliente, int $unidadId, string $nombre, string $url): int
    {
        $respuesta = $cliente->post('/unidades/calendarios/agregar', [
            'unidad_id' => $unidadId, 'nombre' => $nombre, 'url' => $url,
        ]);
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        return (int) $respuesta->json()['calendario']['id'];
    }

    //Un bloqueo ya guardado, del calendario $calendarioId o cargado a mano si es null
    private function bloqueoEnBase(int $unidadId, string $desde, string $hasta, ?int $calendarioId): int
    {
        $pdo = $this->pdo();
        $propietario = $pdo->query("SELECT propietario_id FROM unidades WHERE id = $unidadId")->fetchColumn();
        $consulta = $pdo->prepare(
            'INSERT INTO bloqueos_calendario (unidad_id, fecha_desde, fecha_hasta, motivo, detalle, creado_por,
                                              calendario_id, uid_externo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $consulta->execute([
            $unidadId, $desde, $hasta, 'reserva_externa', 'De prueba', $propietario,
            $calendarioId, $calendarioId === null ? null : 'uid-' . $desde,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function existeBloqueo(int $id): bool
    {
        return $this->pdo()->query("SELECT COUNT(*) FROM bloqueos_calendario WHERE id = $id")->fetchColumn() > 0;
    }
}
