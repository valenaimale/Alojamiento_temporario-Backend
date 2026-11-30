<?php

namespace Tests\Unitarios;

use App\Validacion\CambioDeFechas;
use PHPUnit\Framework\TestCase;

//La cuenta de un cambio de fechas (RF-27, docs/api/cambio-de-fechas.md y decisión #81): qué tipo de cambio es, cuánto
//se retiene al reducir, cuánto queda de saldo y cuánto se paga en el momento. Sin base: CambioDeFechas::tipo y ::cuenta.
final class CambioDeFechasTest extends TestCase
{
    //Lo de una reserva de $350.000 con seña de $70.000 pagada y el saldo pendiente, en el tramo de 50 %
    private function entrada(array $cambios = []): array
    {
        return $cambios + [
            'tipo'                 => CambioDeFechas::CORRER,
            'importe_anterior'     => '350000.00',
            'importe_nuevo'        => '350000.00',
            'sena'                 => '70000.00',
            'pagado'               => '70000.00',
            'porcentaje_retencion' => '50.00',
            'saldo_pagado'         => false,
            'cobro_nuevo_llego'    => false,
        ];
    }

    // ---------- tipo ----------

    //Mismo ingreso y salida más tarde es extender
    public function test_MismoIngresoYSalidaMasTardeEsExtender(): void
    {
        // Arrange
        $anterior = ['2026-12-05', '2026-12-10'];

        // Act
        $tipo = CambioDeFechas::tipo(...$anterior, ...['2026-12-05', '2026-12-12']);

        // Assert
        $this->assertSame(CambioDeFechas::EXTENDER, $tipo);
    }

    //Fechas dentro de las actuales, con menos noches, es reducir (también si corta por adelante)
    public function test_FechasDentroDeLasActualesEsReducir(): void
    {
        // Arrange
        $anterior = ['2026-12-05', '2026-12-10'];

        // Act
        $porDetras = CambioDeFechas::tipo(...$anterior, ...['2026-12-05', '2026-12-08']);
        $porDelante = CambioDeFechas::tipo(...$anterior, ...['2026-12-07', '2026-12-10']);

        // Assert
        $this->assertSame([CambioDeFechas::REDUCIR, CambioDeFechas::REDUCIR], [$porDetras, $porDelante]);
    }

    //Cualquier otro cambio es correr, aunque tenga las mismas noches o más
    public function test_OtroCambioEsCorrer(): void
    {
        // Arrange
        $anterior = ['2026-12-05', '2026-12-10'];

        // Act
        $corrida = CambioDeFechas::tipo(...$anterior, ...['2026-12-08', '2026-12-13']);
        $antesYMasLarga = CambioDeFechas::tipo(...$anterior, ...['2026-12-03', '2026-12-10']);

        // Assert
        $this->assertSame([CambioDeFechas::CORRER, CambioDeFechas::CORRER], [$corrida, $antesYMasLarga]);
    }

    // ---------- cuenta ----------

    //Si el total sube y el saldo no está pagado, la diferencia se suma al saldo y no se paga nada ahora
    public function test_LaSubaSeSumaAlSaldoSiNoEstaPagado(): void
    {
        // Arrange
        $entrada = $this->entrada(['tipo' => CambioDeFechas::EXTENDER, 'importe_nuevo' => '420000.00']);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(
            ['diferencia' => '70000.00', 'retencion' => '0.00', 'a_pagar_ahora' => '0.00', 'devolucion' => '0.00',
             'saldo_nuevo' => '350000.00', 'se_paga_ahora' => false],
            $cuenta
        );
    }

    //Con el saldo ya pagado, la suba se paga en el momento
    public function test_ConElSaldoPagadoLaSubaSePagaAhora(): void
    {
        // Arrange
        $entrada = $this->entrada([
            'tipo' => CambioDeFechas::EXTENDER, 'importe_nuevo' => '420000.00', 'pagado' => '350000.00', 'saldo_pagado' => true,
        ]);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['70000.00', '0.00', true], [$cuenta['a_pagar_ahora'], $cuenta['saldo_nuevo'], $cuenta['se_paga_ahora']]);
    }

    //Si la fecha de cobro nueva ya llegó, se paga ahora todo lo que falta: la diferencia más el saldo pendiente
    public function test_SiElCobroNuevoYaLlegoSePagaTodoLoQueFalta(): void
    {
        // Arrange
        $entrada = $this->entrada(['importe_nuevo' => '380000.00', 'cobro_nuevo_llego' => true]);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['310000.00', '0.00', true], [$cuenta['a_pagar_ahora'], $cuenta['saldo_nuevo'], $cuenta['se_paga_ahora']]);
    }

    //Correr a fechas más baratas descuenta la diferencia del saldo, sin retención (L2-66)
    public function test_LaBajaAlCorrerSeDescuentaDelSaldoSinRetencion(): void
    {
        // Arrange
        $entrada = $this->entrada(['importe_nuevo' => '320000.00']);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['-30000.00', '0.00', '250000.00', '0.00'],
            [$cuenta['diferencia'], $cuenta['retencion'], $cuenta['saldo_nuevo'], $cuenta['devolucion']]);
    }

    //Reducir retiene el % del tramo sobre la parte de la seña de las noches liberadas: 50 % × $70.000 × 1/5 = $7.000
    public function test_ReducirRetieneSobreLaParteDeLaSenaDeLasNochesLiberadas(): void
    {
        // Arrange
        $entrada = $this->entrada(['tipo' => CambioDeFechas::REDUCIR, 'importe_nuevo' => '280000.00']);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['-70000.00', '7000.00', '217000.00'], [$cuenta['diferencia'], $cuenta['retencion'], $cuenta['saldo_nuevo']]);
    }

    //Decisión #81: si lo pagado ya supera el total nuevo (saldo pago), el cambio no puede bajar el total
    public function test_ConElSaldoPagadoNoSePuedeBajarElTotal(): void
    {
        // Arrange
        $entrada = $this->entrada(['importe_nuevo' => '320000.00', 'pagado' => '350000.00', 'saldo_pagado' => true]);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['error' => CambioDeFechas::ERROR_BAJA_CON_SALDO_PAGO], $cuenta);
    }

    //Si lo pagado alcanza justo para el total nuevo, no queda saldo ni hay que pagar nada
    public function test_SiLoPagadoAlcanzaJustoNoQuedaNadaPorPagar(): void
    {
        // Arrange
        $entrada = $this->entrada(['importe_nuevo' => '70000.00']);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame(['0.00', '0.00', false], [$cuenta['saldo_nuevo'], $cuenta['a_pagar_ahora'], $cuenta['se_paga_ahora']]);
    }

    //La retención se redondea a centavos: 70 % × $33.333,33 × 1/3 = $7.777,78
    public function test_LaRetencionSeRedondeaACentavos(): void
    {
        // Arrange
        $entrada = $this->entrada([
            'tipo' => CambioDeFechas::REDUCIR, 'importe_anterior' => '300000.00', 'importe_nuevo' => '200000.00',
            'sena' => '33333.33', 'pagado' => '33333.33', 'porcentaje_retencion' => '70.00',
        ]);

        // Act
        $cuenta = CambioDeFechas::cuenta($entrada);

        // Assert
        $this->assertSame('7777.78', $cuenta['retencion']);
    }
}
