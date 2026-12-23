<?php

namespace Tests\Unitarios;

use App\Validacion\Notificaciones;
use PHPUnit\Framework\TestCase;

//Qué dice cada notificación y a quién le llega (Notificaciones::avisos), sin base de datos
final class NotificacionesTest extends TestCase
{
    private const DATOS = ['unidad' => 'Brisa de Ajó', 'ingreso' => '2026-12-20', 'egreso' => '2026-12-23', 'unidad_id' => 7];

    //El recordatorio del saldo le dice al huésped cuánto y hasta cuándo
    public function testElRecordatorioDelSaldoDiceCuantoYHastaCuando(): void
    {
        // Act
        $avisos = Notificaciones::avisos('reserva.recordatorio_saldo', ['debe' => '168000.00', 'limite' => '2026-12-15', 'numero' => 1], self::DATOS);
        // Assert
        $this->assertSame([[
            'huesped', 'Pagá el saldo de tu reserva en Brisa de Ajó',
            'Tenés hasta el 15/12/2026 para pagar $ 168.000,00. Si no, la reserva se cancela sola.',
        ]], $avisos);
    }

    //En una grupal, el recordatorio nombra todas las unidades y avisa que se cancelan todas
    public function testElRecordatorioDeUnaGrupalNombraTodasLasUnidades(): void
    {
        $avisos = Notificaciones::avisos('reserva.recordatorio_saldo', ['debe' => '72.00', 'limite' => '2026-12-25', 'numero' => 1,
            'unidades' => 'Depto 1, Depto 2, Depto 3', 'vence_hoy' => false, 'grupal' => true], self::DATOS);
        $this->assertSame([[
            'huesped', 'Pagá el saldo de tu reserva en Depto 1, Depto 2, Depto 3',
            'Tenés hasta el 25/12/2026 para pagar $ 72,00. Si no, se cancelan solas todas las unidades.',
        ]], $avisos);
    }

    //El mismo día del límite el recordatorio dice que es el último día
    public function testElUltimoRecordatorioDiceQueEsElUltimoDia(): void
    {
        $avisos = Notificaciones::avisos('reserva.recordatorio_saldo', ['debe' => '168000.00', 'limite' => '2026-12-15', 'numero' => 3,
            'unidades' => 'Brisa de Ajó', 'vence_hoy' => true, 'grupal' => false], self::DATOS);
        $this->assertSame([[
            'huesped', 'Hoy es el último día para pagar el saldo de tu reserva en Brisa de Ajó',
            'Pagá $ 168.000,00 antes de que termine el día. Si no, mañana la reserva se cancela sola.',
        ]], $avisos);
    }

    //Si cancela el propietario, el huésped se entera del motivo y de cuánto le devuelven
    public function testLaCancelacionDelPropietarioLeExplicaAlHuesped(): void
    {
        // Act
        $avisos = Notificaciones::avisos('reserva.cancelada', ['por' => 'propietario', 'motivo' => 'Se rompió el calefón', 'devolucion' => '42000.00'], self::DATOS);
        // Assert
        $this->assertSame(['huesped', 'Se canceló tu reserva en Brisa de Ajó',
            'Del 20/12/2026 al 23/12/2026. La canceló el propietario. Motivo: Se rompió el calefón. Te devolvemos $ 42.000,00.'], $avisos[0]);
        $this->assertSame(['propietario', 'administrador'], array_column(array_slice($avisos, 1), 0));
    }

    //Si cancela el propio huésped, se le habla en primera persona y se le dice cuánto se retiene y cuánto se le devuelve
    public function testLaCancelacionDelHuespedLeDiceCuantoSeRetiene(): void
    {
        $avisos = Notificaciones::avisos('reserva.cancelada', ['por' => 'huesped', 'retencion' => '2000.00', 'devolucion' => '8000.00'], self::DATOS);
        $this->assertSame(['huesped', 'Cancelaste tu reserva en Brisa de Ajó',
            'Del 20/12/2026 al 23/12/2026. Según la política de cancelación se retienen $ 2.000,00. Te devolvemos $ 8.000,00.'], $avisos[0]);
    }

    //La excepción del propietario dice el total devuelto (lo de la política más lo del propietario), no solo la excepción
    public function testLaExcepcionDiceElTotalDevuelto(): void
    {
        $conPolitica = Notificaciones::avisos('reserva.excepcion_dada', ['excepcion' => '1.00', 'devuelto_antes' => '8000.00'], self::DATOS);
        $sinPolitica = Notificaciones::avisos('reserva.excepcion_dada', ['excepcion' => '500.00', 'devuelto_antes' => '0.00'], self::DATOS);
        $this->assertSame([['huesped', 'El propietario te devuelve $ 1,00 más por Brisa de Ajó',
            'En total te devolvemos $ 8.001,00: $ 8.000,00 que ya te devolvimos al cancelar y $ 1,00 que decidió devolverte el propietario de lo retenido.'
            . ' Lo del propietario te llega a tu billetera en los próximos minutos.']], $conPolitica);
        $this->assertStringStartsWith('En total te devolvemos $ 500,00, que decidió devolverte el propietario', $sinPolitica[0][2]);
    }

    //Cuando se paga la liquidación con una excepción, al huésped le avisa que ya le llegó lo del propietario
    public function testLaLiquidacionConExcepcionLeAvisaAlHuesped(): void
    {
        $con = Notificaciones::avisos('liquidacion.pagada', ['excepcion' => '1.00'], self::DATOS);
        $sin = Notificaciones::avisos('liquidacion.pagada', [], self::DATOS);
        $this->assertSame(['huesped', 'Te devolvimos $ 1,00 más', 'Lo que te devolvió el propietario de Brisa de Ajó ya está en tu billetera.'], $con[0]);
        $this->assertSame(['propietario', 'administrador'], array_column($sin, 0));
    }

    //Una sincronización sin conflictos no le avisa a nadie; con conflictos, al propietario
    public function testLaSincronizacionSoloAvisaSiHayConflictos(): void
    {
        // Act
        $sin = Notificaciones::avisos('calendario.sincronizado', ['calendario' => 'Booking', 'bloqueadas' => 2, 'liberadas' => 0, 'conflictos' => 0], self::DATOS);
        $con = Notificaciones::avisos('calendario.sincronizado', ['calendario' => 'Booking', 'bloqueadas' => 0, 'liberadas' => 0, 'conflictos' => 2], self::DATOS);
        // Assert
        $this->assertSame([], $sin);
        $this->assertSame([['propietario', 'Conflicto con Booking en Brisa de Ajó',
            'Hay 2 noches ocupadas en Booking que también tienen una reserva en la app. Revisalas.']], $con);
    }

    //Los eventos de cuentas y de publicación no generan avisos
    public function testLosEventosSinInteresadosNoAvisan(): void
    {
        // Act
        $avisos = array_map(fn ($tipo) => Notificaciones::avisos($tipo, [], self::DATOS), ['cuenta.inicio_sesion', 'unidad.publicada', 'reserva.creada']);
        // Assert
        $this->assertSame([[], [], []], $avisos);
    }
}
