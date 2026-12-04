<?php

namespace Tests\Integracion;

use Tests\Soporte\ClienteApi;

//Cambiar las fechas de una reserva (RF-27, docs/api/cambio-de-fechas.md y decisión #81): GET /reservas/cambio-fechas
//cotiza, POST /reservas/cambio-fechas aplica el cambio o crea la reserva de pago, que se paga como una seña
//(POST /pagos/confirmar). Usa el verificador simulado: un hash que no termina en "dead" ni en "0000" se confirma.
final class CambioDeFechasTest extends CasoDeIntegracion
{
    private array $propietario;
    private int $unidadId;
    private array $huesped;
    private ClienteApi $cliente;
    private int $reservaId;

    //Antes de cada test: una unidad con $70.000 por noche y una reserva confirmada de 5 noches ($350.000) dentro de
    //40 días, con la seña de $70.000 pagada y el saldo de $280.000 pendiente. Retiene 30 %, 50 % y 70 % de la seña:
    //a 35 días del cobro está en el tramo de más de 30 (30 %).
    protected function setUp(): void
    {
        $this->propietario = $this->crearPropietarioEnBase();
        $this->unidadId = $this->crearUnidadEnBase($this->propietario['id'], [
            'nombre' => 'Cabaña del Río', 'estado_publicacion' => 'publicada', 'capacidad' => 4,
        ]);
        $this->agregarFotoEnBase($this->unidadId);
        $this->cargarPreciosEnBase($this->unidadId, $this->fecha('today'), $this->fecha('+90 days'), 70000, $this->propietario['id']);

        $this->huesped = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$this->huesped['id']]);
        $this->cliente = $this->iniciarSesion($this->huesped['mail']);
        $this->reservaId = $this->reservaEnBase($this->huesped['id'], '+40 days', '+45 days');
    }

    //Después de cada test: borra las reservas de la unidad con lo que cuelga de ellas (la base se comparte con otros
    //tests). Las reservas de pago van primero: apuntan a la original con una clave foránea.
    protected function tearDown(): void
    {
        $ids = $this->pdo()->query("SELECT id FROM reservas WHERE unidad_id = {$this->unidadId}")->fetchAll(\PDO::FETCH_COLUMN);
        if ($ids === []) {
            return;
        }
        $lista = implode(', ', array_map('intval', $ids));
        foreach (['pagos', 'liquidaciones', 'recordatorios_saldo', 'estadias'] as $tabla) {
            $this->pdo()->exec("DELETE FROM $tabla WHERE reserva_id IN ($lista)");
        }
        $this->pdo()->exec("DELETE FROM reservas WHERE id IN ($lista) AND cambio_de_reserva_id IS NOT NULL");
        $this->pdo()->exec("DELETE FROM reservas WHERE id IN ($lista)");
    }

    // ---------- ayudantes ----------

    //Una reserva confirmada de la unidad guardada directo en la base, con la seña pagada. Devuelve su id.
    //$saldoPagado: también el saldo (monto_faltante en 0 y un pago del saldo confirmado).
    private function reservaEnBase(int $huespedId, string $ingreso, string $egreso, bool $saldoPagado = false): int
    {
        $noches = (new \DateTimeImmutable($this->fecha($ingreso)))->diff(new \DateTimeImmutable($this->fecha($egreso)))->days;
        $total = 70000 * $noches;
        $cobro = (new \DateTimeImmutable($this->fecha($ingreso)))->modify('-5 days')->format('Y-m-d');
        $this->pdo()->prepare(
            "INSERT INTO reservas (unidad_id, huesped_id, fecha_ingreso, fecha_egreso, cantidad_personas, estado, importe_total,
                                   porcentaje_sena, importe_sena, monto_faltante, fecha_cobro, retencion_mas_de_30,
                                   retencion_de_15_a_30, retencion_menos_de_15, politica_aceptada_en)
             VALUES (?, ?, ?, ?, 2, 'confirmada', ?, 20, 70000, ?, ?, 30, 50, 70, UTC_TIMESTAMP())"
        )->execute([$this->unidadId, $huespedId, $this->fecha($ingreso), $this->fecha($egreso), $total,
                    $saldoPagado ? 0 : $total - 70000, $cobro]);
        $id = (int) $this->pdo()->lastInsertId();
        $this->pagoEnBase($id, 'sena', '70000.00');
        if ($saldoPagado) {
            $this->pagoEnBase($id, 'saldo', number_format($total - 70000, 2, '.', ''));
        }
        return $id;
    }

    //Un pago confirmado de la reserva (1 ETH = $100.000.000)
    private function pagoEnBase(int $reservaId, string $tipo, string $pesos): void
    {
        $this->pdo()->prepare(
            "INSERT INTO pagos (reserva_id, tipo, monto_pesos, monto_wei, pesos_por_eth, billetera, red, tx_hash, estado, creado_en, confirmado_en)
             VALUES (?, ?, ?, ?, '100000000.00', '0x000000000000000000000000000000000000beef', 31337, ?, 'confirmado', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([$reservaId, $tipo, $pesos, bcmul(bcdiv($pesos, '100000000', 18), '1000000000000000000', 0), $this->hash()]);
    }

    //Un hash de transacción válido y único que el verificador simulado confirma
    private function hash(): string
    {
        return '0x' . bin2hex(random_bytes(31)) . 'a1';
    }

    private function cotizar(string $ingreso, string $egreso, ?ClienteApi $cliente = null, ?int $reservaId = null)
    {
        return ($cliente ?? $this->cliente)->get('/reservas/cambio-fechas', [
            'reserva_id' => $reservaId ?? $this->reservaId, 'ingreso' => $this->fecha($ingreso), 'egreso' => $this->fecha($egreso),
        ]);
    }

    private function confirmar(string $ingreso, string $egreso, ?int $reservaId = null)
    {
        return $this->cliente->post('/reservas/cambio-fechas', [
            'reserva_id' => $reservaId ?? $this->reservaId, 'ingreso' => $this->fecha($ingreso), 'egreso' => $this->fecha($egreso),
        ]);
    }

    private function filaReserva(int $reservaId): array
    {
        return $this->pdo()->query("SELECT * FROM reservas WHERE id = $reservaId")->fetch();
    }

    private function cambios(): array
    {
        return $this->pdo()->query("SELECT * FROM cambios_de_fecha WHERE reserva_id = {$this->reservaId} ORDER BY id")->fetchAll();
    }

    //La reserva del huésped en Mis reservas (o null si no está en la lista)
    private function enMisReservas(int $reservaId): ?array
    {
        foreach ($this->cliente->get('/reservas/mias')->json()['reservas'] as $reserva) {
            if ($reserva['id'] === $reservaId) {
                return $reserva;
            }
        }
        return null;
    }

    //Deja el saldo de la reserva del setUp pagado
    private function pagarSaldoEnBase(): void
    {
        $this->pagoEnBase($this->reservaId, 'saldo', '280000.00');
        $this->pdo()->exec("UPDATE reservas SET monto_faltante = 0 WHERE id = {$this->reservaId}");
    }

    //Crea un cambio que se paga en el momento (con el saldo pagado, extender 2 noches) y devuelve la respuesta
    private function cambioParaPagar(): array
    {
        $this->pagarSaldoEnBase();
        $respuesta = $this->confirmar('+40 days', '+47 days');
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        return $respuesta->json();
    }

    // ---------- cotizar ----------

    //Extender con el saldo pendiente: la diferencia se suma al saldo, no se paga nada ahora y no se guarda nada
    public function test_CotizarExtenderSumaLaDiferenciaAlSaldoSinGuardar(): void
    {
        // Arrange
        $antes = $this->filaReserva($this->reservaId);

        // Act
        $respuesta = $this->cotizar('+40 days', '+47 days');

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $cotizacion = $respuesta->json();
        $this->assertSame(
            ['extender', 7, '490000.00', '140000.00', '70000.00', '0.00', '0.00', '420000.00', false],
            [$cotizacion['tipo'], $cotizacion['nuevo']['noches'], $cotizacion['nuevo']['importe_total'], $cotizacion['diferencia'],
             $cotizacion['pagado'], $cotizacion['retencion'], $cotizacion['a_pagar_ahora'], $cotizacion['saldo_nuevo'], $cotizacion['se_paga_ahora']]
        );
        $this->assertSame($this->fecha('+35 days'), $cotizacion['nuevo']['fecha_cobro']);//el ingreso no cambia
        $this->assertEquals($antes, $this->filaReserva($this->reservaId));
        $this->assertSame([], $this->cambios());
    }

    //Acortar retiene el 30 % de la seña entera, como una cancelación: 30 % × $70.000 = $21.000 (#84)
    public function test_CotizarReducirRetieneSobreLaSenaEntera(): void
    {
        // Arrange: la reserva es del +40 al +45; se queda con 3 noches

        // Act
        $cotizacion = $this->cotizar('+40 days', '+43 days')->json();

        // Assert
        //$210.000 + $21.000 − $70.000 ya pagados
        $this->assertSame(['reducir', '-140000.00', '21000.00', '161000.00'],
            [$cotizacion['tipo'], $cotizacion['diferencia'], $cotizacion['retencion'], $cotizacion['saldo_nuevo']]);
    }

    //Las noches de la propia reserva cuentan como libres: se puede correr un par de días encima de las actuales
    public function test_LasNochesDeLaPropiaReservaCuentanComoLibres(): void
    {
        // Arrange: la reserva ocupa del +40 al +45

        // Act
        $respuesta = $this->cotizar('+42 days', '+47 days');

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame(['correr', '0.00'], [$respuesta->json()['tipo'], $respuesta->json()['diferencia']]);
    }

    //Las noches de otra reserva siguen ocupadas
    public function test_NoSePuedeCorrerANochesDeOtraReserva(): void
    {
        // Arrange
        $otro = $this->crearUsuarioEnBase('huesped');
        $this->reservaEnBase($otro['id'], '+46 days', '+48 days');

        // Act
        $respuesta = $this->cotizar('+42 days', '+47 days');

        // Assert
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('Hay noches ocupadas en esas fechas', $respuesta->json()['error']);
    }

    //La reserva de otro huésped "no existe"
    public function test_LaReservaDeOtroHuespedDevuelve404(): void
    {
        // Arrange
        $otro = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$otro['id']]);
        $clienteDelOtro = $this->iniciarSesion($otro['mail']);

        // Act
        $respuesta = $this->cotizar('+40 days', '+47 days', $clienteDelOtro);

        // Assert
        $this->assertSame(404, $respuesta->codigo, $respuesta->cuerpo);
    }

    //Pedir las mismas fechas no es un cambio
    public function test_LasMismasFechasDevuelven409(): void
    {
        // Arrange: la reserva es del +40 al +45

        // Act
        $respuesta = $this->cotizar('+40 days', '+45 days');

        // Assert
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('Esas son las fechas que ya tenés', $respuesta->json()['error']);
    }

    //Las fechas se validan como al buscar: un egreso antes del ingreso es un 422
    public function test_FechasInvalidasDevuelven422(): void
    {
        // Arrange: egreso anterior al ingreso

        // Act
        $respuesta = $this->cotizar('+47 days', '+44 days');

        // Assert
        $this->assertSame(422, $respuesta->codigo, $respuesta->cuerpo);
    }

    //El día del ingreso ya no se cambian las fechas
    public function test_ElDiaDelIngresoYaNoSeCambian(): void
    {
        // Arrange
        $deHoy = $this->reservaEnBase($this->huesped['id'], 'today', '+3 days');

        // Act
        $respuesta = $this->cotizar('+60 days', '+63 days', null, $deHoy);

        // Assert
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('Las fechas se cambian hasta el día anterior al ingreso', $respuesta->json()['error']);
    }

    //Decisión #81: con el saldo pagado, el cambio no puede bajar el total por debajo de lo pagado
    public function test_ConElSaldoPagadoNoSePuedeBajarElTotal(): void
    {
        // Arrange
        $this->pagarSaldoEnBase();

        // Act
        $respuesta = $this->cotizar('+40 days', '+43 days');

        // Assert
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertStringContainsString('no puede bajar el total', $respuesta->json()['error']);
    }

    // ---------- confirmar sin pagar en el momento ----------

    //Extender con el saldo pendiente aplica el cambio enseguida: fechas, total, saldo y fecha de cobro nuevos
    public function test_ConfirmarExtenderAplicaElCambio(): void
    {
        // Arrange: el saldo está pendiente

        // Act
        $respuesta = $this->confirmar('+40 days', '+47 days');

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('aplicado', $respuesta->json()['cambio']['estado']);
        $reserva = $this->filaReserva($this->reservaId);
        $this->assertSame([$this->fecha('+40 days'), $this->fecha('+47 days'), '490000.00', '420000.00', $this->fecha('+35 days')],
            [$reserva['fecha_ingreso'], $reserva['fecha_egreso'], $reserva['importe_total'], $reserva['monto_faltante'], $reserva['fecha_cobro']]);
        $this->assertSame(['extender', 'aplicado'], [$this->cambios()[0]['tipo'], $this->cambios()[0]['estado']]);
    }

    //Correr mueve las fechas y la fecha de cobro, y libera las noches viejas
    public function test_ConfirmarCorrerLiberaLasNochesViejas(): void
    {
        // Arrange
        $this->assertSame(200, $this->confirmar('+50 days', '+55 days')->codigo);
        $otro = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$otro['id']]);
        $clienteDelOtro = $this->iniciarSesion($otro['mail']);

        // Act: otro huésped reserva las noches que se liberaron
        $respuesta = $clienteDelOtro->post('/reservas/crear', [
            'unidad_id' => $this->unidadId, 'ingreso' => $this->fecha('+40 days'), 'egreso' => $this->fecha('+45 days'), 'personas' => 2,
            'acepta_politica' => true,
        ]);

        // Assert
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame($this->fecha('+45 days'), $this->filaReserva($this->reservaId)['fecha_cobro']);
    }

    //Un pago de un cambio anterior no debe mantener ocupadas las fechas que la original ya liberó al moverse otra vez.
    public function test_CorrerDespuesDeUnCambioPagadoLiberaTambienLasNochesDelPagoAnterior(): void
    {
        // Arrange: primero se extiende y paga; luego se mueve la estadía completa a otras fechas.
        $pagoId = $this->cambioParaPagar()['reserva_pago']['id'];
        $pagado = $this->cliente->post('/pagos/confirmar', ['reserva_id' => $pagoId, 'tx_hash' => $this->hash(), 'tipo' => 'sena']);
        $this->assertSame(200, $pagado->codigo, $pagado->cuerpo);
        $movida = $this->confirmar('+50 days', '+57 days');
        $this->assertSame(200, $movida->codigo, $movida->cuerpo);
        $otro = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$otro['id']]);
        $clienteDelOtro = $this->iniciarSesion($otro['mail']);

        // Act: otro huésped reserva todas las noches liberadas, incluidas las del pago anterior.
        $respuesta = $clienteDelOtro->post('/reservas/crear', [
            'unidad_id' => $this->unidadId, 'ingreso' => $this->fecha('+40 days'), 'egreso' => $this->fecha('+47 days'),
            'personas' => 2, 'acepta_politica' => true,
        ]);

        // Assert.
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('confirmada', $this->filaReserva($pagoId)['estado']);
    }

    //Hasta pagar el cambio, sus noches nuevas siguen guardadas aunque la reserva original conserve las anteriores.
    public function test_ElCambioPendienteMantieneOcupadasLasNochesNuevas(): void
    {
        // Arrange.
        $this->cambioParaPagar();
        $otro = $this->crearUsuarioEnBase('huesped');
        $this->pdo()->prepare('UPDATE usuarios SET mail_verificado_en = UTC_TIMESTAMP() WHERE id = ?')->execute([$otro['id']]);
        $clienteDelOtro = $this->iniciarSesion($otro['mail']);

        // Act.
        $respuesta = $clienteDelOtro->post('/reservas/crear', [
            'unidad_id' => $this->unidadId, 'ingreso' => $this->fecha('+45 days'), 'egreso' => $this->fecha('+47 days'),
            'personas' => 2, 'acepta_politica' => true,
        ]);

        // Assert.
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
    }

    //Mis reservas muestra el cambio aplicado y deja pedir otro
    public function test_MisReservasMuestraLosCambiosAplicados(): void
    {
        // Arrange
        $this->confirmar('+40 days', '+47 days');

        // Act
        $reserva = $this->enMisReservas($this->reservaId);

        // Assert
        $this->assertTrue($reserva['puede_cambiar_fechas']);
        $this->assertNull($reserva['cambio_pendiente']);
        $this->assertCount(1, $reserva['cambios_de_fecha']);
        $this->assertSame(['extender', $this->fecha('+45 days'), $this->fecha('+47 days')],
            [$reserva['cambios_de_fecha'][0]['tipo'], $reserva['cambios_de_fecha'][0]['egreso_anterior'], $reserva['cambios_de_fecha'][0]['egreso_nuevo']]);
    }

    // ---------- pagar en el momento ----------

    //Con el saldo pagado, extender crea la reserva de pago pendiente por la diferencia y la original no cambia todavía
    public function test_ConElSaldoPagadoSeCreaLaReservaDePago(): void
    {
        // Arrange + Act
        $resultado = $this->cambioParaPagar();

        // Assert
        $this->assertSame(['pendiente_pago', '140000.00'], [$resultado['cambio']['estado'], $resultado['reserva_pago']['importe_total']]);
        $pago = $this->filaReserva($resultado['reserva_pago']['id']);
        $this->assertSame(['pendiente', $this->reservaId, null, '140000.00'],
            [$pago['estado'], (int) $pago['cambio_de_reserva_id'], $pago['grupo_id'], $pago['importe_sena']]);
        $this->assertSame($this->fecha('+45 days'), $this->filaReserva($this->reservaId)['fecha_egreso']);
    }

    //La reserva de pago no aparece suelta en Mis reservas: viene como cambio_pendiente de la original
    public function test_LaReservaDePagoVieneDentroDeLaOriginal(): void
    {
        // Arrange
        $resultado = $this->cambioParaPagar();

        // Act
        $original = $this->enMisReservas($this->reservaId);
        $suelta = $this->enMisReservas($resultado['reserva_pago']['id']);

        // Assert
        $this->assertNull($suelta);
        $this->assertFalse($original['puede_cambiar_fechas']);
        $this->assertSame([$resultado['reserva_pago']['id'], '140000.00'],
            [$original['cambio_pendiente']['reserva_pago_id'], $original['cambio_pendiente']['a_pagar']]);
    }

    //Mientras un cambio espera el pago, no se puede pedir otro
    public function test_SoloUnCambioEsperandoElPago(): void
    {
        // Arrange
        $this->cambioParaPagar();

        // Act
        $respuesta = $this->confirmar('+40 days', '+48 days');

        // Assert
        $this->assertSame(409, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('Ya tenés un cambio de fechas esperando el pago', $respuesta->json()['error']);
    }

    //Pagar la reserva de pago aplica el cambio en la original
    public function test_PagarLaReservaDePagoAplicaElCambio(): void
    {
        // Arrange
        $resultado = $this->cambioParaPagar();

        // Act
        $respuesta = $this->cliente->post('/pagos/confirmar', [
            'reserva_id' => $resultado['reserva_pago']['id'], 'tx_hash' => $this->hash(), 'tipo' => 'sena',
        ]);

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertStringContainsString('Pagaste el cambio de fechas', $respuesta->json()['ok']);
        $reserva = $this->filaReserva($this->reservaId);
        $this->assertSame([$this->fecha('+47 days'), '490000.00', '0.00'], [$reserva['fecha_egreso'], $reserva['importe_total'], $reserva['monto_faltante']]);
        $this->assertSame('aplicado', $this->cambios()[0]['estado']);
        $this->assertSame('confirmada', $this->filaReserva($resultado['reserva_pago']['id'])['estado']);
    }

    //Si la reserva de pago vence sin pagarse, el cambio queda vencido, la original sigue igual y se puede pedir otro
    public function test_SiLaReservaDePagoVenceElCambioQuedaVencido(): void
    {
        // Arrange
        $resultado = $this->cambioParaPagar();
        $this->pdo()->exec("UPDATE reservas SET bloqueo_expira_en = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = {$resultado['reserva_pago']['id']}");

        // Act
        $respuesta = $this->cotizar('+40 days', '+46 days');

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $this->assertSame('vencido', $this->cambios()[0]['estado']);
        $this->assertSame($this->fecha('+45 days'), $this->filaReserva($this->reservaId)['fecha_egreso']);
    }

    //Mientras el cambio espera el pago, el saldo de la original no se paga suelto: el cambio ya lo incluye
    public function test_ConUnCambioEsperandoElPagoNoSePagaElSaldoSuelto(): void
    {
        // Arrange: el saldo pendiente, y un cambio a 3 días del ingreso nuevo (la fecha de cobro nueva ya llegó)
        $respuesta = $this->confirmar('+3 days', '+8 days');
        $this->assertSame(201, $respuesta->codigo, $respuesta->cuerpo);

        // Act
        $saldo = $this->cliente->get('/pagos/saldo', ['reserva_id' => $this->reservaId]);

        // Assert
        $this->assertSame(409, $saldo->codigo, $saldo->cuerpo);
        $this->assertSame('280000.00', $respuesta->json()['reserva_pago']['importe_total']);//la diferencia (0) más el saldo pendiente
    }

    // ---------- la reserva de pago sigue a la original ----------

    //Con el ingreso registrado se liquidan las dos, y la original no queda "retenida por deuda" aunque parte de su
    //total se haya pagado en la reserva de pago
    public function test_ConElIngresoSeLiquidanLaOriginalYLaReservaDePago(): void
    {
        // Arrange
        $pagoId = $this->cambioParaPagar()['reserva_pago']['id'];
        $this->cliente->post('/pagos/confirmar', ['reserva_id' => $pagoId, 'tx_hash' => $this->hash(), 'tipo' => 'sena']);
        $this->pdo()->prepare(
            'INSERT INTO estadias (reserva_id, ingreso_en, ingreso_registrado_en, ingreso_operador_id, ingreso_evento_id)
             VALUES (?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, UUID())'
        )->execute([$this->reservaId, $this->propietario['id']]);

        // Act
        [$codigo, $salida] = $this->correrScript('generar-liquidaciones.php', '--guardar');

        // Assert
        $this->assertSame(0, $codigo, $salida);
        $liquidaciones = $this->pdo()->query(
            "SELECT reserva_id, importe_cobrado, estado FROM liquidaciones WHERE reserva_id IN ({$this->reservaId}, $pagoId) ORDER BY reserva_id"
        )->fetchAll();
        $this->assertSame([
            ['reserva_id' => $this->reservaId, 'importe_cobrado' => '350000.00', 'estado' => 'pendiente'],
            ['reserva_id' => $pagoId, 'importe_cobrado' => '140000.00', 'estado' => 'pendiente'],
        ], array_map(fn ($f) => ['reserva_id' => (int) $f['reserva_id']] + $f, $liquidaciones));
    }

    //Un no-show de la original arrastra a su reserva de pago pagada, que tampoco es candidata por su cuenta
    public function test_ElNoShowDeLaOriginalArrastraALaReservaDePago(): void
    {
        // Arrange: el cambio pagado, y la original pasa a haber empezado hace 3 días sin ingreso registrado
        $pagoId = $this->cambioParaPagar()['reserva_pago']['id'];
        $this->cliente->post('/pagos/confirmar', ['reserva_id' => $pagoId, 'tx_hash' => $this->hash(), 'tipo' => 'sena']);
        $this->pdo()->prepare('UPDATE reservas SET fecha_ingreso = ?, fecha_egreso = ? WHERE id IN (?, ?)')
            ->execute([$this->fecha('-3 days'), $this->fecha('+4 days'), $this->reservaId, $pagoId]);

        // Act
        [$codigo, $salida] = $this->correrScript('marcar-no-shows.php', '--marcar');

        // Assert
        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(['no_show', 'no_show'], [$this->filaReserva($this->reservaId)['estado'], $this->filaReserva($pagoId)['estado']]);
        $this->assertSame($this->filaReserva($this->reservaId)['no_show_en'], $this->filaReserva($pagoId)['no_show_en']);
    }

    //Corre un script de scripts/ contra la base de prueba, con sus argumentos. Devuelve [código de salida, lo que imprimió].
    private function correrScript(string $script, string ...$argumentos): array
    {
        $db = \Tests\Soporte\EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'script');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, RAIZ . "/scripts/$script", ...$argumentos],[1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        $salida = stream_get_contents($tuberias[1]);
        $codigo = proc_close($proceso);
        @unlink($errores);
        return [$codigo, $salida];
    }

    //Si el propietario cancela la original, la reserva de pago pagada se cancela con ella y se le devuelve
    public function test_LaCancelacionDelPropietarioDevuelveTambienLaReservaDePago(): void
    {
        // Arrange
        $resultado = $this->cambioParaPagar();
        $this->cliente->post('/pagos/confirmar', ['reserva_id' => $resultado['reserva_pago']['id'], 'tx_hash' => $this->hash(), 'tipo' => 'sena']);
        $propietario = $this->iniciarSesion($this->propietario['mail']);

        // Act
        $respuesta = $propietario->post('/unidades/reservas/cancelar', ['reserva_id' => $this->reservaId, 'motivo' => 'Se rompió el calefón']);

        // Assert
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $pagoId = $resultado['reserva_pago']['id'];
        $this->assertSame('cancelada', $this->filaReserva($pagoId)['estado']);
        $devueltoDelCambio = $this->pdo()->query("SELECT monto_pesos FROM pagos WHERE reserva_id = $pagoId AND tipo = 'devolucion'")->fetchColumn();
        $this->assertSame('140000.00', $devueltoDelCambio);
    }
}
