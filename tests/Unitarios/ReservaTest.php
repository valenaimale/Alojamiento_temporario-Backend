<?php

namespace Tests\Unitarios;

use App\Models\Reserva;
use PHPUnit\Framework\TestCase;

//Las reglas de pago del model Reserva, sin base: qué se puede pagar según el estado, cuándo vence la seña
//y hasta cuándo se paga el saldo.
final class ReservaTest extends TestCase
{
    private const AHORA = '2026-12-01 15:00:00';//UTC, como bloqueo_expira_en

    //Una pendiente con la seña todavía en plazo se puede pagar; el saldo no, primero va la seña
    public function testPendienteEnPlazoPagaLaSenaYNoElSaldo(): void
    {
        // Arrange
        $reserva = $this->reserva(['estado' => 'pendiente', 'bloqueo_expira_en' => '2026-12-01 15:10:00']);

        // Act
        $sena = $reserva->problemaParaPagar(Reserva::SENA, self::AHORA);
        $saldo = $reserva->problemaParaPagar(Reserva::SALDO, self::AHORA);

        // Assert
        $this->assertNull($sena);
        $this->assertSame('Primero tenés que pagar la seña', $saldo->getMessage());
        $this->assertSame(Reserva::SENA, $reserva->tipoDePagoQueSigue());
        $this->assertSame('2026-12-01T15:10:00Z', $reserva->venceEnIso(self::AHORA));
    }

    //Una pendiente a la que se le pasó el plazo ya es 'expirada' y no se puede pagar (409)
    public function testPendienteVencidaNoSePuedePagar(): void
    {
        // Arrange: vence justo ahora (el límite cuenta como vencido)
        $reserva = $this->reserva(['estado' => 'pendiente', 'bloqueo_expira_en' => self::AHORA]);

        // Act
        $problema = $reserva->problemaParaPagar(Reserva::SENA, self::AHORA);

        // Assert
        $this->assertTrue($reserva->vencida(self::AHORA));
        $this->assertSame('expirada', $reserva->estadoVisible(self::AHORA));
        $this->assertStringStartsWith('Se venció el plazo para pagar la seña', $problema->getMessage());
        $this->assertSame(409, $problema->codigoHttp());
        $this->assertNull($reserva->venceEnIso(self::AHORA));
    }

    //Una confirmada con saldo paga el saldo; la seña ya está pagada
    public function testConfirmadaPagaElSaldoYNoLaSena(): void
    {
        // Arrange
        $reserva = $this->reserva(['estado' => 'confirmada', 'monto_faltante' => '45000.00']);

        // Act
        $saldo = $reserva->problemaParaPagar(Reserva::SALDO, self::AHORA);
        $sena = $reserva->problemaParaPagar(Reserva::SENA, self::AHORA);

        // Assert
        $this->assertNull($saldo);
        $this->assertSame('La seña de esa reserva ya está pagada', $sena->getMessage());
        $this->assertSame('45000.00', $reserva->monto(Reserva::SALDO));
        $this->assertSame('15000.00', $reserva->monto(Reserva::SENA));
    }

    //Sin nada que pagar: el saldo ya está pagado, y si la seña fue el total cuenta como pago total
    public function testSaldoEnCeroYaEstaPagado(): void
    {
        // Arrange
        $reserva = $this->reserva(['estado' => 'confirmada', 'monto_faltante' => '0.00']);

        // Act
        $problema = $reserva->problemaParaPagar(Reserva::SALDO, self::AHORA);

        // Assert
        $this->assertSame('El saldo de esa reserva ya está pagado', $problema->getMessage());
        $this->assertTrue($reserva->pagoTotal());
        $this->assertNull($reserva->saldoDelAviso());
    }

    //Cancelada, finalizada o de un grupo: cada una con su motivo
    public function testOtrosEstadosNoSePaganConSuMotivo(): void
    {
        // Arrange
        $cancelada = $this->reserva(['estado' => 'cancelada']);
        $finalizada = $this->reserva(['estado' => 'finalizada']);
        $deUnGrupo = $this->reserva(['grupo_id' => '4']);

        // Act y Assert
        $this->assertSame('Esa reserva está cancelada', $cancelada->problemaParaPagar(Reserva::SALDO, self::AHORA)->getMessage());
        $this->assertSame('Esa estadía ya terminó', $finalizada->problemaParaPagar(Reserva::SALDO, self::AHORA)->getMessage());
        $this->assertStringStartsWith('Esta reserva es parte de una reserva grupal', $deUnGrupo->problemaDeGrupo()->getMessage());
        $this->assertNull($cancelada->problemaDeGrupo());
    }

    //El saldo se paga hasta la fecha de cobro, o hasta el ingreso si es antes (#75), y se avisa en el mail de la seña
    public function testLimiteDelSaldoYAvisoDeLaSena(): void
    {
        // Arrange: cobro el 10, ingreso el 8 → el límite es el 8
        $reserva = $this->reserva(['estado' => 'confirmada', 'monto_faltante' => '45000.00',
                                   'fecha_cobro' => '2026-12-10', 'fecha_ingreso' => '2026-12-08']);

        // Act
        $aviso = $reserva->saldoDelAviso();

        // Assert
        $this->assertSame('2026-12-08', $reserva->limiteDelSaldo());
        $this->assertFalse($reserva->saldoVencido('2026-12-10'));
        $this->assertTrue($reserva->saldoVencido('2026-12-11'));
        $this->assertSame(['monto' => '45000.00', 'fecha_cobro' => '2026-12-10', 'limite' => '2026-12-08', 'retencion' => '0'], $aviso);
    }

    //Arma la fila con sus columnas como texto, como las devuelve MySQL, y la reserva con Reserva::desdeFila
    public function testDesdeFilaConvierteLosIdsYRecortaLosHorarios(): void
    {
        // Act
        $reserva = $this->reserva(['extiende_reserva_id' => '9']);

        // Assert
        $this->assertSame(12, $reserva->id);
        $this->assertSame(9, $reserva->extiendeReservaId);
        $this->assertNull($reserva->cambioDeReservaId);
        $this->assertSame(['check_in' => '14:00', 'check_out' => '10:00'], $reserva->horarios());
    }

    //Una reserva confirmada de ejemplo, con los cambios pedidos
    private function reserva(array $cambios = []): Reserva
    {
        return Reserva::desdeFila($cambios + [
            'id' => '12', 'estado' => 'confirmada', 'bloqueo_expira_en' => null, 'extiende_reserva_id' => null,
            'cambio_de_reserva_id' => null, 'importe_sena' => '15000.00', 'monto_faltante' => '45000.00',
            'fecha_cobro' => null, 'retencion_menos_de_15' => '0', 'fecha_ingreso' => '2026-12-20',
            'fecha_egreso' => '2026-12-24', 'grupo_id' => null, 'unidad_nombre' => 'Cabaña del Mar',
            'hora_check_in' => '14:00:00', 'hora_check_out' => '10:00:00',
        ]);
    }
}
