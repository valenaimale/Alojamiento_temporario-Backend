<?php

namespace Tests\Unitarios;

use App\Validacion\Ubicacion;
use PHPUnit\Framework\TestCase;

// Reglas del punto que el propietario hace público.
final class UbicacionTest extends TestCase
{
    // Una coordenada sola nunca identifica una unidad.
    public function test_RechazaUnPuntoIncompleto(): void
    {
        // Arrange
        $datos = ['latitud' => 0];
        // Act
        $resultado = Ubicacion::validar($datos);
        // Assert
        $this->assertArrayHasKey('error', $resultado);
    }

    // Sin punto no hay búsqueda por cercanía; con punto y sin radio, se usa el radio por defecto (5 km).
    public function test_LaCercaniaEsOpcionalYTieneRadioPorDefecto(): void
    {
        // Arrange
        $punto = ['-36.9', '-56.7', ''];
        // Act
        $sinPunto = Ubicacion::validarCercania('', '', '');
        $conPunto = Ubicacion::validarCercania(...$punto);
        // Assert
        $this->assertNull($sinPunto);
        $this->assertSame(['latitud' => -36.9, 'longitud' => -56.7, 'radio_metros' => 5000], $conPunto);
    }

    // Un punto a medias, fuera del mapa o con un radio fuera de 0,1 a 10000 km se rechaza.
    public function test_RechazaUnaCercaniaInvalida(): void
    {
        // Arrange
        $casos = [['-36.9', '', ''], ['abc', '-56.7', ''], ['95', '-56.7', ''], ['-36.9', '-56.7', '0'], ['-36.9', '-56.7', '10001'], ['-36.9', '-56.7', 'x']];
        // Act
        $resultados = array_map(fn ($caso) => Ubicacion::validarCercania(...$caso), $casos);
        // Assert
        foreach ($resultados as $i => $resultado) {
            $this->assertArrayHasKey('error', $resultado, "caso $i");
        }
    }

    // La distancia entre dos puntos conocidos: Mar de Ajó a San Bernardo son unos 3,9 km; un punto consigo mismo, 0.
    public function test_CalculaLaDistanciaEnMetros(): void
    {
        // Arrange
        [$marDeAjo, $sanBernardo] = [[-36.7228, -56.6772], [-36.6880, -56.6766]];
        // Act
        $distancia = Ubicacion::distanciaMetros(...$marDeAjo, ...$sanBernardo);
        $mismoPunto = Ubicacion::distanciaMetros(...$marDeAjo, ...$marDeAjo);
        // Assert
        $this->assertEqualsWithDelta(3870, $distancia, 20);
        $this->assertSame(0, $mismoPunto);
    }
}
