<?php

namespace Tests\Unitarios;

use App\Validacion\CalendarioICal;
use PHPUnit\Framework\TestCase;

//Leer el calendario iCal de Booking y de Airbnb (US3.5, RF-16). No toca la base ni la red: recibe el texto.
//Los dos ejemplos son del formato que publican esas plataformas, con DTEND exclusivo.
final class CalendarioICalTest extends TestCase
{
    //Un evento del 10 al 15 ocupa las noches del 10 al 14: DTEND es el día de la salida, no una noche
    public function testUnEventoOcupaLasNochesHastaElDiaAnteriorALaSalida(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            self::evento('abc-123', '20270310', '20270315', 'CLOSED - Not available'),
        ]));

        $this->assertCount(1, $eventos);
        $this->assertSame('abc-123', $eventos[0]['uid']);
        $this->assertSame('2027-03-10', $eventos[0]['desde']);
        $this->assertSame('2027-03-14', $eventos[0]['hasta']);
        $this->assertSame('CLOSED - Not available', $eventos[0]['resumen']);
    }

    //Lo que publicamos se lee de vuelta con las mismas noches: la salida (DTEND) no es una noche ocupada
    public function testElCalendarioQueArmamosSeLeeConLasMismasNoches(): void
    {
        $ical = CalendarioICal::armar([
            ['uid' => 'reserva-7@haylugar', 'desde' => '2027-03-10', 'salida' => '2027-03-13', 'resumen' => 'HayLugar: reservado'],
        ], '20261219T120000Z');

        $this->assertSame(
            [['uid' => 'reserva-7@haylugar', 'desde' => '2027-03-10', 'hasta' => '2027-03-12', 'resumen' => 'HayLugar: reservado']],
            CalendarioICal::eventos($ical)
        );
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ical);
        $this->assertStringContainsString("DTSTAMP:20261219T120000Z\r\n", $ical);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ical);
    }

    //Los eventos vienen ordenados por fecha, como se leen en la agenda
    public function testLosEventosSalenOrdenadosPorFecha(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            self::evento('b', '20270401', '20270403'),
            self::evento('a', '20270310', '20270315'),
        ]));

        $this->assertSame(['2027-03-10', '2027-04-01'], array_column($eventos, 'desde'));
    }

    //Una reserva cancelada en la otra plataforma no bloquea nada: esas noches volvieron a estar libres
    public function testUnEventoCanceladoNoBloqueaNoches(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            "BEGIN:VEVENT\nUID:cancelada\nDTSTART;VALUE=DATE:20270310\nDTEND;VALUE=DATE:20270315\nSTATUS:CANCELLED\nEND:VEVENT",
        ]));

        $this->assertSame([], $eventos);
    }

    //Un evento de un día suelto (entra y sale el mismo día, o al día siguiente sin dormir) no ocupa noches
    public function testUnEventoSinNochesSeSaltea(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            self::evento('mismo-dia', '20270310', '20270310'),
            self::evento('sin-dormir', '20270312', '20270312'),
        ]));

        $this->assertSame([], $eventos);
    }

    //Sin fechas no hay nada que bloquear, y un calendario con basura no rompe la sincronización
    public function testLoQueNoSeEntiendeSeIgnoraEnVezDeRomper(): void
    {
        $this->assertSame([], CalendarioICal::eventos('cualquier cosa que no sea un calendario'));
        $this->assertSame([], CalendarioICal::eventos(''));
        $this->assertSame([], CalendarioICal::eventos(self::calendario(["BEGIN:VEVENT\nUID:sin-fechas\nEND:VEVENT"])));
    }

    //Las plataformas mandan las horas en UTC: el día se toma como viene, porque la reserva es por noches y
    //convertir el huso movería el bloqueo un día entero
    public function testLasFechasConHoraSeLeenPorElDia(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            "BEGIN:VEVENT\nUID:con-hora\nDTSTART:20270310T140000Z\nDTEND:20270315T100000Z\nEND:VEVENT",
        ]));

        $this->assertSame('2027-03-10', $eventos[0]['desde']);
        $this->assertSame('2027-03-14', $eventos[0]['hasta']);
    }

    //iCal parte las líneas largas y las sigue con un espacio: si no se desdoblan, el resumen se lee cortado
    public function testLasLineasPlegadasSeVuelvenAUnir(): void
    {
        $eventos = CalendarioICal::eventos(self::calendario([
            "BEGIN:VEVENT\nUID:plegado\nDTSTART;VALUE=DATE:20270310\nDTEND;VALUE=DATE:20270312\nSUMMARY:Reserva de\n  Airbnb\nEND:VEVENT",
        ]));

        $this->assertSame('Reserva de Airbnb', $eventos[0]['resumen']);
    }

    //Un evento que no cambió no se vuelve a bloquear: la sincronización corre cada pocos minutos
    public function testUnEventoIgualNoGeneraCambios(): void
    {
        $existentes = [['id' => 7, 'uid_externo' => 'abc', 'fecha_desde' => '2027-03-10', 'fecha_hasta' => '2027-03-14']];
        $eventos = [['uid' => 'abc', 'desde' => '2027-03-10', 'hasta' => '2027-03-14', 'resumen' => '']];

        $cambios = CalendarioICal::cambios($existentes, $eventos);

        $this->assertSame(['altas' => [], 'bajas' => []], $cambios);
    }

    //Si el evento cambió de fechas, se borra el bloqueo viejo y se crea el nuevo (hay que volver a controlar que
    //no pise nada); si desapareció del calendario, se libera
    public function testUnEventoQueCambioOQueYaNoEstaLiberaSuBloqueo(): void
    {
        $existentes = [
            ['id' => 7, 'uid_externo' => 'movido', 'fecha_desde' => '2027-03-10', 'fecha_hasta' => '2027-03-14'],
            ['id' => 8, 'uid_externo' => 'borrado', 'fecha_desde' => '2027-04-01', 'fecha_hasta' => '2027-04-03'],
        ];
        $eventos = [['uid' => 'movido', 'desde' => '2027-03-11', 'hasta' => '2027-03-14', 'resumen' => '']];

        $cambios = CalendarioICal::cambios($existentes, $eventos);

        $this->assertSame([7, 8], $cambios['bajas']);
        $this->assertSame(['movido'], array_column($cambios['altas'], 'uid'));
    }

    //Un calendario que no es de reservas (uno personal, con miles de eventos) se corta
    public function testSeCortaEnElMaximoDeEventos(): void
    {
        $muchos = [];
        for ($i = 0; $i < CalendarioICal::MAXIMO_EVENTOS + 50; $i++) {
            $muchos[] = self::evento("evento-$i", '20270310', '20270312');
        }

        $this->assertCount(CalendarioICal::MAXIMO_EVENTOS, CalendarioICal::eventos(self::calendario($muchos)));
    }

    private static function calendario(array $eventos): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Booking.com//EN\r\n"
            . implode("\r\n", array_map(fn (string $e) => str_replace("\n", "\r\n", $e), $eventos))
            . "\r\nEND:VCALENDAR\r\n";
    }

    private static function evento(string $uid, string $desde, string $hasta, string $resumen = 'Reserva'): string
    {
        return "BEGIN:VEVENT\nUID:$uid\nDTSTART;VALUE=DATE:$desde\nDTEND;VALUE=DATE:$hasta\nSUMMARY:$resumen\nEND:VEVENT";
    }
}
