<?php

namespace Tests\Unitarios;

use App\Validacion\ValidadorDocumentos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

//RNF de validación de datos: el DNI y el CUIT se validan en el backend, sin confiar en el front.
final class ValidadorDocumentosTest extends TestCase
{
    //El DNI se normaliza sacando puntos, guiones y espacios
    public function testNormalizarDniSacaPuntosGuionesYEspacios(): void
    {
        $this->assertSame('30123456', ValidadorDocumentos::normalizarDni('30.123.456'));
        $this->assertSame('30123456', ValidadorDocumentos::normalizarDni('30 123-456'));
    }

    //Solo es válido un DNI de 7 u 8 números
    #[DataProvider('dnis')]
    public function testEsDniValido(string $dni, bool $esperado): void
    {
        $this->assertSame($esperado, ValidadorDocumentos::esDniValido($dni));
    }

    //Cada caso: un DNI y si es válido
    public static function dnis(): array
    {
        return [
            '8 dígitos'           => ['30123456', true],
            '7 dígitos'           => ['1234567', true],
            '6 dígitos'           => ['123456', false],
            '9 dígitos'           => ['123456789', false],
            'con letras'          => ['3012345A', false],
            'sin normalizar'      => ['30.123.456', false],
            'vacío'               => ['', false],
        ];
    }

    //El CUIT se normaliza sacando los guiones
    public function testNormalizarCuit(): void
    {
        $this->assertSame('20301234563', ValidadorDocumentos::normalizarCuit('20-30123456-3'));
    }

    //Solo es válido un CUIT de 11 números con su dígito verificador correcto
    #[DataProvider('cuits')]
    public function testEsCuitValido(string $cuit, bool $esperado): void
    {
        $this->assertSame($esperado, ValidadorDocumentos::esCuitValido($cuit));
    }

    //Cada caso: un CUIT y si es válido
    public static function cuits(): array
    {
        return [
            'válido'                                  => ['20301234563', true],
            'válido con dígito verificador 0'         => ['20300000070', true],
            'dígito verificador incorrecto'           => ['20301234569', false],
            'base cuyo verificador sería 10'          => ['20300000020', false],
            '10 dígitos'                              => ['2030123456', false],
            '12 dígitos'                              => ['203012345630', false],
            'con letras'                              => ['2030123456A', false],
            'sin normalizar'                          => ['20-30123456-3', false],
        ];
    }
}
