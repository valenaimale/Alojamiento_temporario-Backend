<?php

namespace Tests\Unitarios;

use App\Validacion\ComprobanteLiquidacion;
use App\Validacion\Devolucion;
use App\Validacion\VerificadorBlockchain;
use PHPUnit\Framework\TestCase;

//Los datos que el comprobante agrega a los importes (RF-19, RN-25): la política que se aplicó, la cancelación,
//el enlace al explorador y los datos que le faltan a quien tiene que facturar.
//Ninguno toca la base: reciben la fila de la liquidación, así que se prueban sin servidor.
final class ComprobanteLiquidacionTest extends TestCase
{
    //La política que el huésped aceptó al reservar: retiene 30 %, 50 % o 70 % de la seña según el tramo
    private const RETENCIONES = [
        'retencion_mas_de_30'   => '30.00',
        'retencion_de_15_a_30'  => '50.00',
        'retencion_menos_de_15' => '70.00',
    ];

    private const COBRO_DEL_SALDO = '2027-03-01';
    private const HASH = '0x1111111111111111111111111111111111111111111111111111111111111111';

    //Una cancelación del huésped cae en el tramo que le toca por los días que faltaban para el cobro del saldo,
    //y el comprobante muestra el porcentaje de ESE tramo: es el que decidió cuánto se retuvo.
    public function testLaCancelacionDelHuespedMuestraElTramoYElPorcentajeQueSeAplico(): void
    {
        $politica = ComprobanteLiquidacion::politica(self::cancelada('2027-02-09'));//20 días antes del cobro

        $this->assertSame(ComprobanteLiquidacion::CANCELO_EL_HUESPED, $politica['caso']);
        $this->assertSame(Devolucion::DE_15_A_30, $politica['tramo']);
        $this->assertSame(20, $politica['dias_hasta_cobro']);
        $this->assertSame('50.00', $politica['porcentaje_retencion']);
    }

    //Los cortes son los mismos que usa la devolución: más de 30 días, de 15 a 30, y menos de 15
    public function testCadaTramoSeMideContraLaFechaDeCobroDelSaldo(): void
    {
        $tramoDe = fn (string $dia) => ComprobanteLiquidacion::politica(self::cancelada($dia))['tramo'];

        $this->assertSame(Devolucion::MAS_DE_30, $tramoDe('2027-01-29'));   //31 días antes
        $this->assertSame(Devolucion::DE_15_A_30, $tramoDe('2027-01-30'));  //30 días antes
        $this->assertSame(Devolucion::DE_15_A_30, $tramoDe('2027-02-14'));  //15 días antes
        $this->assertSame(Devolucion::MENOS_DE_15, $tramoDe('2027-02-15')); //14 días antes
    }

    //Si el cobro del saldo ya había pasado, los días quedan en negativo y el tramo es el último
    public function testCancelarDespuesDelCobroDelSaldoEsElTramoMasCaro(): void
    {
        $politica = ComprobanteLiquidacion::politica(self::cancelada('2027-03-06'));

        $this->assertSame(Devolucion::MENOS_DE_15, $politica['tramo']);
        $this->assertSame(-5, $politica['dias_hasta_cobro']);
        $this->assertSame('70.00', $politica['porcentaje_retencion']);
    }

    //Si cancela el propietario se le devuelve todo al huésped (#63): no hubo tramo que aplicar, y el comprobante
    //no puede decir que se retuvo un porcentaje. Las retenciones aceptadas se muestran igual, como referencia.
    public function testSiCancelaElPropietarioNoHayTramoNiPorcentaje(): void
    {
        $politica = ComprobanteLiquidacion::politica(self::cancelada('2027-02-09', 'propietario'));

        $this->assertSame(ComprobanteLiquidacion::CANCELO_LA_OTRA_PARTE, $politica['caso']);
        $this->assertNull($politica['tramo']);
        $this->assertNull($politica['porcentaje_retencion']);
        $this->assertSame('50.00', $politica['retenciones'][Devolucion::DE_15_A_30]);
    }

    //En un no-show se retiene todo lo pagado (#67): no entra por la política, se muestra como lo que es
    public function testElNoShowSeMuestraComoSuPropioCasoYNoComoUnTramo(): void
    {
        $fila = self::RETENCIONES + ['reserva_estado' => 'no_show', 'cancelada_en' => null, 'cancelada_por' => null,
                                     'fecha_cobro' => self::COBRO_DEL_SALDO];

        $politica = ComprobanteLiquidacion::politica($fila);

        $this->assertSame(ComprobanteLiquidacion::NO_SE_PRESENTO, $politica['caso']);
        $this->assertNull($politica['tramo']);
    }

    //Una estadía que terminó normalmente no pasó por la política: no hay nada que explicar
    public function testUnaEstadiaNormalNoTienePoliticaAplicada(): void
    {
        $fila = self::RETENCIONES + ['reserva_estado' => 'finalizada', 'cancelada_en' => null, 'cancelada_por' => null,
                                     'fecha_cobro' => self::COBRO_DEL_SALDO];

        $this->assertNull(ComprobanteLiquidacion::politica($fila));
        $this->assertNull(ComprobanteLiquidacion::cancelacion($fila));
    }

    //Quién canceló y por qué, con el momento en UTC como lo espera el front
    public function testLaCancelacionTraeQuienPorQueYCuandoEnUtc(): void
    {
        $fila = self::cancelada('2027-02-09');
        $fila['motivo_cancelacion'] = 'Se me complicó el viaje';

        $cancelacion = ComprobanteLiquidacion::cancelacion($fila);

        $this->assertSame('huesped', $cancelacion['por']);
        $this->assertSame('Se me complicó el viaje', $cancelacion['motivo']);
        $this->assertSame('2027-02-09T14:30:00Z', $cancelacion['cuando']);
    }

    //El enlace al explorador solo tiene sentido para la red real: la simulada no existe en ningún explorador
    public function testElEnlaceAlExploradorEsSoloParaLaRedReal(): void
    {
        $this->assertSame(
            ComprobanteLiquidacion::EXPLORADOR . self::HASH,
            ComprobanteLiquidacion::enlaceDeTransaccion(self::HASH, VerificadorBlockchain::RED_BASE_SEPOLIA)
        );
        $this->assertNull(ComprobanteLiquidacion::enlaceDeTransaccion(self::HASH, 31337));
        $this->assertNull(ComprobanteLiquidacion::enlaceDeTransaccion(null, VerificadorBlockchain::RED_BASE_SEPOLIA));
    }

    //Sin CUIT el administrador no puede facturar su comisión aparte (RF-19): el comprobante tiene que avisarle
    public function testAvisaCualesDeLosDatosParaFacturarFaltan(): void
    {
        $this->assertSame([], ComprobanteLiquidacion::faltanDatosParaFacturar('30-12345678-9', '12345678'));
        $this->assertSame(['cuit'], ComprobanteLiquidacion::faltanDatosParaFacturar(null, '12345678'));
        $this->assertSame(['dni'], ComprobanteLiquidacion::faltanDatosParaFacturar('30-12345678-9', null));
        $this->assertSame(['cuit', 'dni'], ComprobanteLiquidacion::faltanDatosParaFacturar(null, null));
    }

    //Un dato cargado en blanco es un dato que falta: si no, el comprobante diría que está y no se puede facturar
    public function testUnDatoEnBlancoCuentaComoFaltante(): void
    {
        $this->assertSame(['cuit'], ComprobanteLiquidacion::faltanDatosParaFacturar('   ', '12345678'));
    }

    //Una reserva cancelada por $quien el día $dia, con la política de arriba
    private static function cancelada(string $dia, string $quien = 'huesped'): array
    {
        return self::RETENCIONES + [
            'reserva_estado'     => 'cancelada',
            'cancelada_en'       => "$dia 14:30:00",
            'cancelada_por'      => $quien,
            'motivo_cancelacion' => null,
            'fecha_cobro'        => self::COBRO_DEL_SALDO,
        ];
    }
}
