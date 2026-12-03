<?php

namespace App\Validacion;

//Validación de DNI, CUIT y billetera. Siempre se normaliza primero y se valida el resultado normalizado.
class ValidadorDocumentos
{
    //Saca puntos, guiones y espacios: "30.123.456" → "30123456"
    public static function normalizarDni(string $dni): string
    {
        return preg_replace('/[\s.\-]/', '', $dni);
    }

    //DNI ya normalizado: solo dígitos, 7 u 8
    public static function esDniValido(string $dni): bool
    {
        return preg_match('/^\d{7,8}$/', $dni) === 1;
    }

    //"20-30123456-3" → "20301234563"
    public static function normalizarCuit(string $cuit): string
    {
        return preg_replace('/[\s.\-]/', '', $cuit);
    }

    //CUIT ya normalizado: 11 dígitos y dígito verificador correcto (módulo 11)
    public static function esCuitValido(string $cuit): bool
    {
        if (preg_match('/^\d{11}$/', $cuit) !== 1) {
            return false;
        }
        $pesos = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $suma = 0;
        for ($i = 0; $i < 10; $i++) {
            $suma += (int) $cuit[$i] * $pesos[$i];
        }
        $resto = $suma % 11;
        $verificador = $resto === 0 ? 0 : 11 - $resto;
        if ($verificador === 10) {
            return false;
        }
        return $verificador === (int) $cuit[10];
    }

    //La billetera (dirección de Ethereum) no distingue mayúsculas: se guarda en minúsculas.
    //"  0xAbC…  " → "0xabc…". Las mayúsculas de MetaMask son solo un control de tipeo (EIP-55), no cambian la dirección.
    public static function normalizarBilletera(string $billetera): string
    {
        return strtolower(trim($billetera));
    }

    //Billetera ya normalizada: "0x" y 40 hexadecimales, y que no sea la dirección 0x000…000 (no es de nadie:
    //lo que se le manda se pierde para siempre)
    public static function esBilleteraValida(string $billetera): bool
    {
        return preg_match('/^0x[0-9a-f]{40}$/', $billetera) === 1 && $billetera !== '0x' . str_repeat('0', 40);
    }
}
