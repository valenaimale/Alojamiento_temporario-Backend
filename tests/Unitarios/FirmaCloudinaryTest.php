<?php

namespace Tests\Unitarios;

use App\Validacion\FirmaCloudinary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

//Las subidas firmadas a Cloudinary: la firma, la carpeta de cada unidad y qué URL se acepta como foto de la unidad.
//Sin red ni base: FirmaCloudinary::firmar, publicIdDe y esDeLaUnidad son cuentas.
final class FirmaCloudinaryTest extends TestCase
{
    private const PREFIJO = 'https://res.cloudinary.com/ynclnyuh/image/upload/';

    //La firma coincide con el ejemplo de la documentación de Cloudinary (authentication_signatures)
    public function test_LaFirmaEsLaDeLaDocumentacionDeCloudinary(): void
    {
        // Arrange
        $parametros = ['timestamp' => 1315060510, 'public_id' => 'sample_image', 'eager' => 'w_400,h_300,c_pad|w_260,h_200,c_crop'];

        // Act
        $firma = FirmaCloudinary::firmar($parametros, 'abcd');

        // Assert
        $this->assertSame('bfd09f95f331f558cbd1320e67aa8d488770583e', $firma);
    }

    //api_key, file, cloud_name y resource_type no entran en la firma (así lo define Cloudinary)
    public function test_LosParametrosQueNoSeFirmanNoCambianLaFirma(): void
    {
        // Arrange
        $base = ['folder' => 'unidades/5', 'timestamp' => 1700000000];

        // Act
        $conExtras = FirmaCloudinary::firmar($base + ['api_key' => '123', 'file' => 'x', 'cloud_name' => 'c', 'resource_type' => 'image'], 's');

        // Assert
        $this->assertSame(FirmaCloudinary::firmar($base, 's'), $conExtras);
    }

    //Cada unidad sube a su carpeta, y solo se acepta como foto suya lo que está en esa carpeta
    #[DataProvider('urls')]
    public function test_SoloEsDeLaUnidadLoQueEstaEnSuCarpeta(string $url, bool $esperado): void
    {
        // Arrange
        $unidadId = 5;

        // Act
        $esDeLaUnidad = FirmaCloudinary::esDeLaUnidad($url, $unidadId);

        // Assert
        $this->assertSame($esperado, $esDeLaUnidad);
    }

    public static function urls(): array
    {
        return [
            'en su carpeta, con versión'  => [self::PREFIJO . 'v1700000000/unidades/5/frente_abc.jpg', true],
            'en su carpeta, sin versión'  => [self::PREFIJO . 'unidades/5/frente.png', true],
            'en la carpeta de la 50'      => [self::PREFIJO . 'v1/unidades/50/frente.jpg', false],
            'en otra unidad'              => [self::PREFIJO . 'v1/unidades/6/frente.jpg', false],
            'en una subcarpeta'           => [self::PREFIJO . 'v1/unidades/5/otra/frente.jpg', false],
            'sin carpeta'                 => [self::PREFIJO . 'v1/frente.jpg', false],
            'de otra cuenta'              => ['https://res.cloudinary.com/otra/image/upload/v1/unidades/5/frente.jpg', false],
        ];
    }

    //El public_id es la ruta sin la versión ni la extensión: es lo que pide Cloudinary para borrarla
    public function test_ElPublicIdSacaLaVersionYLaExtension(): void
    {
        // Arrange
        $url = self::PREFIJO . 'v1700000000/unidades/5/frente_abc.jpg';

        // Act
        $publicId = FirmaCloudinary::publicIdDe($url);

        // Assert
        $this->assertSame('unidades/5/frente_abc', $publicId);
    }
}
