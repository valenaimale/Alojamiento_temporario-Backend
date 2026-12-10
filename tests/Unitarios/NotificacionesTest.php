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
