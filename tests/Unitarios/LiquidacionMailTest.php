<?php

namespace Tests\Unitarios;

use App\Mail\LiquidacionMail;
use PHPUnit\Framework\TestCase;

//Los textos del aviso de una liquidación pagada, sin mandar nada: a quién le llega, por qué se liquidó y, en una
//cancelación, cuánto había pagado el huésped, cuánto se le devolvió y cuánto se retuvo.
final class LiquidacionMailTest extends TestCase
{
    //Una estadía normal: le llega al propietario y al administrador, cada uno con lo suyo, y sin cuentas de devolución
    public function testUnaEstadiaLeAvisaAlPropietarioYAlAdministrador(): void
    {
        $mensajes = LiquidacionMail::mensajes($this->fila());

        $this->assertCount(2, $mensajes);
        $this->assertSame('propietario@test.local', $mensajes[0]['usuario']['mail']);
        $this->assertSame('Te pagamos la liquidación de Cabaña del Mar', $mensajes[0]['asunto']);
        $this->assertStringContainsString('Motivo: el huésped ingresó a la estadía.', $mensajes[0]['texto']);
        $this->assertStringContainsString('Recibiste $363.533,05', $mensajes[0]['texto']);
        $this->assertStringNotContainsString('devolvieron', $mensajes[0]['texto']);
        $this->assertSame('administrador@test.local', $mensajes[1]['usuario']['mail']);
        $this->assertSame('Te pagamos la comisión de Cabaña del Mar', $mensajes[1]['asunto']);
        $this->assertStringContainsString('Recibiste $35.123,97', $mensajes[1]['texto']);
    }

    //Una unidad de autogestión no tiene administrador: solo le llega al propietario
    public function testSinAdministradorSoloLeAvisaAlPropietario(): void
    {
        $mensajes = LiquidacionMail::mensajes($this->fila(['administrador_id' => null, 'comision_administrador' => '0.00']));

        $this->assertCount(1, $mensajes);
        $this->assertSame('propietario@test.local', $mensajes[0]['usuario']['mail']);
    }

    //Una cancelación del huésped: los dos ven el motivo y la cuenta completa (pagado = devuelto + retenido)
    public function testUnaCancelacionDelHuespedCuentaLoPagadoYLoDevuelto(): void
    {
        $mensajes = LiquidacionMail::mensajes($this->fila([
            'reserva_estado' => 'cancelada', 'cancelada_por' => 'huesped',
            'pagado_huesped' => '85000.00', 'devuelto_huesped' => '59500.00', 'importe_cobrado' => '25500.00',
            'importe_propietario' => '19762.50', 'comision_administrador' => '3825.00',
        ]));

        foreach ($mensajes as $mensaje) {
            $this->assertStringContainsString('Motivo: el huésped canceló la reserva', $mensaje['texto']);
            $this->assertStringContainsString('El huésped había pagado $85.000,00. Se le devolvieron $59.500,00. Se retuvieron $25.500,00.', $mensaje['texto']);
        }
        $this->assertStringContainsString('Recibiste $3.825,00', $mensajes[1]['texto']);
    }

    //La cancelación automática por saldo impago se nombra como tal, no como si el huésped hubiera cancelado
    public function testLaCancelacionPorSaldoImpagoDiceElMotivo(): void
    {
        $fila = $this->fila(['reserva_estado' => 'cancelada', 'cancelada_por' => 'plataforma']);

        $this->assertStringStartsWith('la reserva se canceló porque el huésped no pagó el saldo a tiempo', LiquidacionMail::motivo($fila));
    }

    //Un no-show y la excepción del propietario: la excepción se cuenta aparte, como parte de lo retenido
    public function testUnNoShowConExcepcionLaMuestra(): void
    {
        $mensajes = LiquidacionMail::mensajes($this->fila([
            'reserva_estado' => 'no_show', 'pagado_huesped' => '425000.00', 'devuelto_huesped' => '0',
            'importe_cobrado' => '425000.00', 'excepcion' => '50000.00',
        ]));

        $this->assertStringContainsString('Motivo: el huésped no se presentó', $mensajes[0]['texto']);
        $this->assertStringNotContainsString('Se le devolvieron', $mensajes[0]['texto']);
        $this->assertStringContainsString('De eso, el propietario le devolvió $50.000,00 como excepción.', $mensajes[0]['texto']);
    }

    //Si se pagó en Base Sepolia, el mail trae el enlace a la transacción; en la red local de prueba, no
    public function testElEnlaceDeLaTransaccionSoloEnLaRedReal(): void
    {
        $real = LiquidacionMail::mensajes($this->fila(['tx_hash' => '0xabc', 'tx_red' => '84532']));
        $local = LiquidacionMail::mensajes($this->fila(['tx_hash' => '0xabc', 'tx_red' => '31337']));

        $this->assertStringContainsString('basescan.org/tx/0xabc', $real[0]['texto']);
        $this->assertStringNotContainsString('BaseScan', $local[0]['texto']);
    }

    //Una fila como la que arma LiquidacionMail::datos(): una estadía con administrador, pagada en la red local
    private function fila(array $cambios = []): array
    {
        return array_merge([
            'reserva_id' => 7, 'unidad' => 'Cabaña del Mar', 'fecha_ingreso' => '2026-12-10', 'fecha_egreso' => '2026-12-15',
            'reserva_estado' => 'finalizada', 'cancelada_por' => null, 'extiende_reserva_id' => null, 'cambio_de_reserva_id' => null,
            'importe_cobrado' => '425000.00', 'importe_propietario' => '363533.05', 'comision_administrador' => '35123.97',
            'excepcion' => '0.00', 'pagado_huesped' => '425000.00', 'devuelto_huesped' => '0',
            'propietario_id' => 1, 'propietario' => 'Paula', 'propietario_mail' => 'propietario@test.local',
            'administrador_id' => 2, 'administrador' => 'Andrés', 'administrador_mail' => 'administrador@test.local',
            'tx_hash' => '0x1', 'tx_red' => '31337',
        ], $cambios);
    }
}
