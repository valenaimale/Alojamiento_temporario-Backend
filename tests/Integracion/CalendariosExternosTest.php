<?php

namespace Tests\Integracion;

use App\Validacion\CalendarioICal;
use Tests\Soporte\EntornoDePrueba;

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

    //Un calendario que trae dos eventos la misma noche (como el de feriados: "Carnaval" e "Inicio del Ramadán")
    //bloquea esa noche una vez y no lo cuenta como conflicto: el bloqueo que la ocupa es del mismo calendario
    public function testDosEventosDelMismoCalendarioLaMismaNocheNoSonConflicto(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Feriados', self::ICAL_AIRBNB);
        $noche = (new \DateTimeImmutable('+40 days'))->format('Ymd');

        $resultado = $this->sincronizar($calendarioId, [
            ['carnaval', $noche, 'Carnaval'],
            ['ramadan', $noche, 'Inicio del Ramadán'],
        ]);

        $this->assertNull($resultado['error']);
        $this->assertSame([], $resultado['conflictos']);
        $this->assertSame(1, $resultado['bloqueadas']);
        $this->assertSame(1, $this->bloqueosDelCalendario($calendarioId));

        //la próxima vuelta tampoco lo reporta ni lo duplica
        $otraVez = $this->sincronizar($calendarioId, [
            ['carnaval', $noche, 'Carnaval'],
            ['ramadan', $noche, 'Inicio del Ramadán'],
        ]);
        $this->assertSame([[], 0, 0], [$otraVez['conflictos'], $otraVez['bloqueadas'], $otraVez['liberadas']]);
        $this->assertSame(1, $this->bloqueosDelCalendario($calendarioId));
    }

    //Si la noche la ocupa un bloqueo cargado a mano (o de otro calendario), sí es un conflicto y no se pisa
    public function testUnBloqueoAManoSigueSiendoConflicto(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_BOOKING);
        $noche = new \DateTimeImmutable('+40 days');
        $this->bloqueoEnBase($unidadId, $noche->format('Y-m-d'), $noche->format('Y-m-d'), null);

        $resultado = $this->sincronizar($calendarioId, [['reserva-1', $noche->format('Ymd'), 'Reservado']]);

        $this->assertSame(0, $resultado['bloqueadas']);
        $this->assertSame(['bloqueo'], array_column($resultado['conflictos'], 'motivo'));
        $this->assertSame(0, $this->bloqueosDelCalendario($calendarioId));
    }

    // ---------- el enlace propio (exportar) ----------

    //El propietario crea el enlace de su unidad; cualquiera que lo tenga lee la agenda en iCal, sin iniciar sesión.
    //Salen la reserva confirmada, la pendiente vigente y el bloqueo a mano; no salen la cancelada, la pendiente
    //vencida, las que ya terminaron ni lo que vino de otro calendario. Y no se filtra ningún dato del huésped.
    public function testElEnlacePropioPublicaLasNochesOcupadasSinDatosDelHuesped(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $huesped = $this->crearUsuarioEnBase('huesped', ['nombre' => 'Nombre Secreto']);
        $confirmada = $this->reservaEnBase($unidadId, $huesped['id'], '+10 days', '+13 days', 'confirmada');
        $vigente = $this->reservaEnBase($unidadId, $huesped['id'], '+20 days', '+22 days', 'pendiente', '+10 minutes');
        $this->reservaEnBase($unidadId, $huesped['id'], '+30 days', '+32 days', 'pendiente', '-1 minute');
        $this->reservaEnBase($unidadId, $huesped['id'], '+40 days', '+42 days', 'cancelada');
        $this->reservaEnBase($unidadId, $huesped['id'], '-5 days', '-2 days', 'finalizada');
        $aMano = $this->bloqueoEnBase($unidadId, $this->fecha('+50 days'), $this->fecha('+51 days'), null);
        $booking = $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_BOOKING);
        $this->bloqueoEnBase($unidadId, $this->fecha('+60 days'), $this->fecha('+61 days'), $booking);

        $this->assertNull($cliente->get('/unidades/calendarios', ['id' => $unidadId])->json()['enlace_propio']);
        $ruta = $this->crearEnlace($cliente, $unidadId);
        $this->assertSame($ruta, $cliente->get('/unidades/calendarios', ['id' => $unidadId])->json()['enlace_propio']);
        $respuesta = $this->leer($ruta);

        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertStringStartsWith('text/calendar', (string) $respuesta->header('Content-Type'));
        $this->assertSame([
            ["reserva-$confirmada@haylugar", $this->fecha('+10 days'), $this->fecha('+12 days')],
            ["reserva-$vigente@haylugar", $this->fecha('+20 days'), $this->fecha('+21 days')],
            ["bloqueo-$aMano@haylugar", $this->fecha('+50 days'), $this->fecha('+51 days')],
        ], array_map(fn ($e) => [$e['uid'], $e['desde'], $e['hasta']], CalendarioICal::eventos($respuesta->cuerpo)));
        $this->assertStringNotContainsString('Secreto', $respuesta->cuerpo);
        $this->assertStringNotContainsString($huesped['mail'], $respuesta->cuerpo);
    }

    //La ida y la vuelta: lo que publica una unidad bloquea las mismas noches en otra que lee ese enlace, y si la
    //reserva se cancela, en la lectura siguiente se liberan
    public function testLoQuePublicaUnaUnidadLoLeeOtraYSeLiberaAlCancelar(): void
    {
        [$cliente, $origen] = $this->unidadDePropietario();
        $huesped = $this->crearUsuarioEnBase('huesped');
        $reserva = $this->reservaEnBase($origen, $huesped['id'], '+10 days', '+13 days', 'confirmada');
        $ruta = $this->crearEnlace($cliente, $origen);
        [$otro, $destino] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($otro, $destino, 'HayLugar', 'https://ejemplo.com' . $ruta);

        $alta = $this->sincronizar($calendarioId, [], null, $this->leer($ruta)->cuerpo);
        $noches = $this->pdo()->query("SELECT fecha_desde, fecha_hasta FROM bloqueos_calendario WHERE calendario_id = $calendarioId")->fetch(\PDO::FETCH_NUM);
        $this->pdo()->exec("UPDATE reservas SET estado = 'cancelada' WHERE id = $reserva");
        $baja = $this->sincronizar($calendarioId, [], null, $this->leer($ruta)->cuerpo);

        $this->assertSame(1, $alta['bloqueadas']);
        $this->assertSame([$this->fecha('+10 days'), $this->fecha('+12 days')], $noches);
        $this->assertSame(1, $baja['liberadas']);
        $this->assertSame(0, $this->bloqueosDelCalendario($calendarioId));
    }

    //Al cambiar el enlace, el anterior deja de andar. Con un token inventado o sin token, 404.
    public function testAlCambiarElEnlaceElAnteriorDejaDeAndar(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $viejo = $this->crearEnlace($cliente, $unidadId);
        $nuevo = $this->crearEnlace($cliente, $unidadId);

        $this->assertNotSame($viejo, $nuevo);
        $this->assertSame(404, $this->leer($viejo)->codigo);
        $this->assertSame(200, $this->leer($nuevo)->codigo);
        foreach (['/calendario.ics', '/calendario.ics?token=inventado', '/calendario.ics?token=' . str_repeat('a', 32)] as $ruta) {
            $this->assertSame(404, $this->leer($ruta)->codigo, $ruta);
        }
    }

    //Solo quien maneja la unidad puede crear su enlace
    public function testNadieMasCreaElEnlaceDeOtraUnidad(): void
    {
        [, $unidadId] = $this->unidadDePropietario();
        [$otro] = $this->unidadDePropietario();

        $this->assertSame(404, $otro->post('/unidades/calendarios/enlace', ['unidad_id' => $unidadId])->codigo);
        $this->assertSame(401, $this->cliente()->post('/unidades/calendarios/enlace', ['unidad_id' => $unidadId])->codigo);
    }

    // ---------- ayudas ----------

    //Lee un enlace de calendario sin sesión, como Booking. El cliente de los tests pisa los parámetros que vengan en la
    //ruta, así que van aparte.
    private function leer(string $ruta)
    {
        parse_str((string) parse_url($ruta, PHP_URL_QUERY), $parametros);
        return $this->cliente()->get((string) parse_url($ruta, PHP_URL_PATH), $parametros);
    }

    //Crea (o cambia) el enlace propio de la unidad y devuelve su ruta
    private function crearEnlace($cliente, int $unidadId): string
    {
        $respuesta = $cliente->post('/unidades/calendarios/enlace', ['unidad_id' => $unidadId]);
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertMatchesRegularExpression('#^/calendario\.ics\?token=[0-9a-f]{32}$#', $respuesta->json()['enlace_propio']);
        return $respuesta->json()['enlace_propio'];
    }

    //Una reserva ya guardada en ese estado. $expira: cuándo vence el plazo de la seña, si es pendiente.
    private function reservaEnBase(int $unidadId, int $huespedId, string $ingreso, string $egreso, string $estado, ?string $expira = null): int
    {
        $this->pdo()->prepare(
            'INSERT INTO reservas (unidad_id, huesped_id, fecha_ingreso, fecha_egreso, cantidad_personas, estado, bloqueo_expira_en, importe_total,
                                   porcentaje_sena, importe_sena, retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15, politica_aceptada_en)
             VALUES (?, ?, ?, ?, 2, ?, ?, 100000, 30, 30000, 0, 50, 100, UTC_TIMESTAMP())'
        )->execute([
            $unidadId, $huespedId, $this->fecha($ingreso), $this->fecha($egreso), $estado,
            $expira === null ? null : gmdate('Y-m-d H:i:s', strtotime($expira)),
        ]);
        return (int) $this->pdo()->lastInsertId();
    }

    //Un enlace que no devuelve un iCal (una página web, un link mal copiado) se marca como error del enlace: lo arregla
    //el propietario, así que el cron no lo cuenta como falla. Los bloqueos que ya había traído ese calendario siguen.
    public function testUnEnlaceQueNoEsUnICalEsErrorDelEnlaceYNoBorraNada(): void
    {
        [$cliente, $unidadId] = $this->unidadDePropietario();
        $calendarioId = $this->agregar($cliente, $unidadId, 'Booking', self::ICAL_AIRBNB);
        $bien = $this->sincronizar($calendarioId, [['reserva', (new \DateTimeImmutable('+40 days'))->format('Ymd'), 'Reservado']]);

        $mal = $this->sincronizar($calendarioId, [], 'Esa dirección no devuelve un calendario iCal');

        $this->assertSame([null, false], [$bien['error'], $bien['error_del_enlace']]);
        $this->assertNotNull($mal['error']);
        $this->assertTrue($mal['error_del_enlace']);
        $this->assertSame(1, $this->bloqueosDelCalendario($calendarioId));//la noche bloqueada sigue bloqueada
    }

    //Sincroniza el calendario con un iCal armado acá (sin red): cada evento es [uid, noche Ymd, resumen] de una noche.
    //Con $falla, la bajada falla con ese mensaje, como cuando el enlace no responde o no devuelve un iCal.
    //Con $texto, se lee ese iCal tal cual en lugar de armarlo con $eventos.
    //Corre en un proceso aparte con las variables de la base de prueba: en el proceso del test, Conexion apunta a la
    //base de desarrollo de quien los corre.
    private function sincronizar(int $calendarioId, array $eventos, ?string $falla = null, ?string $texto = null): array
    {
        $ical = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
        foreach ($eventos as [$uid, $noche, $resumen]) {
            $salida = (new \DateTimeImmutable($noche))->modify('+1 day')->format('Ymd');
            $ical .= "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTART;VALUE=DATE:$noche\r\nDTEND;VALUE=DATE:$salida\r\nSUMMARY:$resumen\r\nEND:VEVENT\r\n";
        }
        $ical = $texto ?? $ical . "END:VCALENDAR\r\n";

        $codigo = 'require "vendor/autoload.php";'
            . '$c = App\Database\Conexion::obtener()->query("SELECT * FROM calendarios_externos WHERE id = ' . $calendarioId . '")->fetch();'
            . '$ical = stream_get_contents(STDIN);'
            . ($falla === null ? '$bajar = fn () => $ical;' : '$bajar = fn () => throw new RuntimeException(' . var_export($falla, true) . ');')
            . 'echo json_encode(App\Validacion\SincronizacionDeCalendarios::uno($c, $bajar));';

        $db = EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'ical');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, '-r', $codigo], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        fwrite($tuberias[0], $ical);
        fclose($tuberias[0]);
        $salida = stream_get_contents($tuberias[1]);
        proc_close($proceso);
        @unlink($errores);

        $resultado = json_decode($salida, true);
        $this->assertIsArray($resultado, "La sincronización no devolvió un resultado: $salida");
        return $resultado;
    }

    private function bloqueosDelCalendario(int $calendarioId): int
    {
        return (int) $this->pdo()->query("SELECT COUNT(*) FROM bloqueos_calendario WHERE calendario_id = $calendarioId")->fetchColumn();
    }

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
