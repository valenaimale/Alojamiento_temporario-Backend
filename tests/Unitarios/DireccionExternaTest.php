<?php

namespace Tests\Unitarios;

use App\Validacion\DireccionExterna;
use PHPUnit\Framework\TestCase;

//A dónde puede salir el servidor cuando baja algo que escribió un usuario (el calendario iCal de una unidad,
//US3.5). Lo que se prueba es que no se pueda usar nuestro servidor para mirar la red interna (SSRF).
//El resolver de nombres se reemplaza por uno de mentira: estos tests no consultan el DNS ni salen a internet.
final class DireccionExternaTest extends TestCase
{
    //Un dominio que resuelve a una IP interna no se baja, aunque la dirección parezca de internet.
    //Es la forma más fácil de saltear un control que solo mire el texto del enlace.
    public function testUnDominioQueApuntaAUnaIpInternaSeRechaza(): void
    {
        $this->expectExceptionMessageMatches('/dirección interna/');

        DireccionExterna::resolver('https://parece-de-afuera.com/cal.ics', fn () => ['127.0.0.1']);
    }

    //Railway tiene su red interna en IPv6 privada (fd00::/8): ahí están la base y Redis
    public function testLaRedInternaDeLaNubeSeRechaza(): void
    {
        foreach ([['10.0.0.5'], ['172.16.3.1'], ['192.168.1.10'], ['169.254.169.254'], ['fd12:3456::1'], ['::1'],
                  ['0.0.0.0'], ['::ffff:127.0.0.1']] as $ips) {
            try {
                DireccionExterna::resolver('https://redis.railway.internal/cal.ics', fn () => $ips);
                $this->fail("Dejó salir a {$ips[0]}");
            } catch (\RuntimeException $esperada) {
                $this->assertStringContainsString('interna', $esperada->getMessage());
            }
        }
    }

    //Si CUALQUIERA de las IPs del dominio es interna no se sale: un dominio puede contestar una distinta en cada
    //consulta, así que alcanzaría con tener suerte una vez
    public function testAlcanzaConQueUnaDeSusIpsSeaInterna(): void
    {
        $this->expectExceptionMessageMatches('/dirección interna/');

        DireccionExterna::resolver('https://dos-caras.com/cal.ics', fn () => ['200.10.1.1', '10.0.0.5']);
    }

    //Un calendario de verdad sí se baja, y queda anotada la IP para fijársela a curl
    public function testUnCalendarioDeInternetSeDejaBajar(): void
    {
        $destino = DireccionExterna::resolver('https://ical.booking.com/v1/export?t=abc', fn () => ['200.10.1.1']);

        $this->assertSame('ical.booking.com', $destino['host']);
        $this->assertSame(443, $destino['puerto']);
        $this->assertSame('200.10.1.1', $destino['ip']);
    }

    //Solo http y https: ni file:// para leer archivos del servidor, ni nada raro
    public function testSoloSeSalePorHttpOHttps(): void
    {
        foreach (['file:///etc/passwd', 'ftp://booking.com/cal.ics', 'gopher://booking.com', 'no-es-una-url'] as $url) {
            try {
                DireccionExterna::resolver($url, fn () => ['200.10.1.1']);
                $this->fail("Dejó salir a $url");
            } catch (\RuntimeException $esperada) {
                $this->assertStringContainsString('http', $esperada->getMessage());
            }
        }
    }

    //Una IP interna escrita tal cual tampoco pasa, sin consultar el DNS
    public function testUnaIpInternaEscritaTalCualSeRechaza(): void
    {
        $this->expectExceptionMessageMatches('/dirección interna/');

        DireccionExterna::resolver('http://127.0.0.1:8080/cal.ics', fn () => $this->fail('no hay que resolver una IP'));
    }

    //Un dominio que no existe no es un error raro: se explica
    public function testUnDominioQueNoResuelveLoDice(): void
    {
        $this->expectExceptionMessageMatches('/No pudimos encontrar/');

        DireccionExterna::resolver('https://no-existe.example/cal.ics', fn () => []);
    }

    //Las redirecciones pueden venir enteras o relativas, como en cualquier navegador: se arman contra la anterior
    //y después vuelven a pasar por el mismo control
    public function testLaRedireccionSeArmaContraLaDireccionAnterior(): void
    {
        $anterior = 'https://ical.booking.com/v1/export?t=abc';

        $this->assertSame('https://otro.com/cal.ics', DireccionExterna::absoluta($anterior, 'https://otro.com/cal.ics'));
        $this->assertSame('https://ical.booking.com/cal.ics', DireccionExterna::absoluta($anterior, '/cal.ics'));
        $this->assertSame('https://ical.booking.com/v1/cal.ics', DireccionExterna::absoluta($anterior, 'cal.ics'));
    }

    //El control de IPs, suelto: lo que se deja pasar es exactamente lo que está en internet
    public function testSoloLasIpsDeInternetSonPublicas(): void
    {
        $this->assertTrue(DireccionExterna::ipPublica('200.10.1.1'));
        $this->assertTrue(DireccionExterna::ipPublica('2800:3f0:4000::1'));

        foreach (['127.0.0.1', '10.0.0.1', '172.20.0.1', '192.168.0.1', '169.254.169.254', '0.0.0.0',
                  '::1', 'fd00::1', 'no-es-una-ip'] as $ip) {
            $this->assertFalse(DireccionExterna::ipPublica($ip), "$ip no tendría que ser pública");
        }
    }
}
