<?php

namespace App\Validacion;

use App\Models\Devolucion;

//Lo que el comprobante de una liquidación muestra además de los importes (RF-19, RN-25): cómo terminó la reserva,
//qué política de cancelación se le aplicó, dónde verificar el pago en el explorador de la red y si a quien tiene
//que facturar le faltan los datos para hacerlo.
//
//Por qué va acá y no en el controlador: son reglas, no permisos ni forma de la respuesta. No toca la base (recibe
//la fila que ya trajo LiquidacionesController), así que se prueba con tests unitarios, como Devolucion y Estadisticas.
class ComprobanteLiquidacion
{
    //El explorador de Base Sepolia, la red de prueba donde se pagan las liquidaciones. Una transacción simulada
    //(la red local de desarrollo) no existe en ningún explorador: ahí no hay enlace que dar.
    public const EXPLORADOR = 'https://sepolia.basescan.org/tx/';

    //Qué política se aplicó. Son excluyentes y cada una se le explica distinto al propietario:
    public const CANCELO_EL_HUESPED = 'cancelacion_huesped';   //retuvo el tramo de la política que aceptó al reservar
    public const CANCELO_LA_OTRA_PARTE = 'cancelacion_sin_politica';//canceló el propietario o la plataforma (#63)
    public const NO_SE_PRESENTO = 'no_show';                   //se retuvo todo lo pagado (#67)

    //Los datos con los que el administrador factura su comisión aparte (RF-19)
    public const DATOS_PARA_FACTURAR = ['cuit', 'dni'];

    //La política de cancelación que decidió lo que se retuvo, o null si no hubo cancelación ni no-show: en una
    //estadía normal, una extensión o un cambio de fechas no hay retención que explicar.
    //
    //$fila: reserva_estado, cancelada_en, cancelada_por, fecha_cobro y las 3 retenciones que la reserva guardó
    //al aceptarse la política (son una foto: si el propietario la cambió después, la reserva mantiene la suya).
    //
    //'retenciones' va siempre, también cuando no se aplicó ninguna: es la política que el huésped aceptó, y el
    //comprobante tiene que poder mostrarla aunque esta cancelación no haya pasado por ella.
    public static function politica(array $fila): ?array
    {
        $retenciones = self::retenciones($fila);

        if (($fila['reserva_estado'] ?? null) === 'no_show') {
            return [
                'caso'                 => self::NO_SE_PRESENTO,
                'tramo'                => null,
                'dias_hasta_cobro'     => null,
                'porcentaje_retencion' => null,
                'retenciones'          => $retenciones,
            ];
        }
        if (($fila['cancelada_en'] ?? null) === null) {
            return null;
        }

        $tramo = Estadisticas::tramoDeCancelacion($fila);
        if ($tramo === Estadisticas::OTRAS_CANCELACIONES) {
            return [
                'caso'                 => self::CANCELO_LA_OTRA_PARTE,
                'tramo'                => null,
                'dias_hasta_cobro'     => null,
                'porcentaje_retencion' => null,
                'retenciones'          => $retenciones,
            ];
        }

        return [
            'caso'                 => self::CANCELO_EL_HUESPED,
            'tramo'                => $tramo,
            'dias_hasta_cobro'     => self::diasHastaElCobro($fila),
            'porcentaje_retencion' => $retenciones[$tramo],
            'retenciones'          => $retenciones,
        ];
    }

    //Quién canceló, por qué y cuándo, o null si la reserva no se canceló. El motivo lo escribe quien cancela y
    //puede no estar: cancelar nunca lo exigió.
    public static function cancelacion(array $fila): ?array
    {
        if (($fila['cancelada_en'] ?? null) === null) {
            return null;
        }
        return [
            'por'    => $fila['cancelada_por'],
            'motivo' => $fila['motivo_cancelacion'],
            'cuando' => str_replace(' ', 'T', (string) $fila['cancelada_en']) . 'Z',//la base la guarda en UTC
        ];
    }

    //El enlace para verificar el pago en el explorador, o null si todavía no salió o si salió en la red simulada,
    //que no tiene explorador. Que el comprobante lo traiga armado es lo que hace que cada pantalla no tenga que
    //saber en qué red está ni cómo se arma la URL.
    public static function enlaceDeTransaccion(?string $txHash, ?int $red): ?string
    {
        if ($txHash === null || $red !== VerificadorBlockchain::RED_BASE_SEPOLIA) {
            return null;
        }
        return self::EXPLORADOR . $txHash;
    }

    //Cuáles de los datos para facturar le faltan a quien cobra, en orden ('cuit', 'dni'), o [] si están los dos.
    //El administrador factura su comisión aparte (RF-19): sin CUIT no puede, y el comprobante se lo avisa en vez
    //de dejar el renglón vacío.
    public static function faltanDatosParaFacturar(?string $cuit, ?string $dni): array
    {
        $valores = ['cuit' => $cuit, 'dni' => $dni];
        return array_values(array_filter(
            self::DATOS_PARA_FACTURAR,
            fn (string $dato) => trim((string) $valores[$dato]) === ''
        ));
    }

    //Los tres porcentajes de la política que el huésped aceptó al reservar
    private static function retenciones(array $fila): array
    {
        return [
            Devolucion::MAS_DE_30   => $fila['retencion_' . Devolucion::MAS_DE_30],
            Devolucion::DE_15_A_30  => $fila['retencion_' . Devolucion::DE_15_A_30],
            Devolucion::MENOS_DE_15 => $fila['retencion_' . Devolucion::MENOS_DE_15],
        ];
    }

    //Cuántos días faltaban para el cobro del saldo cuando el huésped canceló (negativo si el cobro ya había
    //pasado). Es el número con el que se eligió el tramo, y el que explica por qué se retuvo ese porcentaje.
    private static function diasHastaElCobro(array $fila): ?int
    {
        $cancelada = ValidadorFechas::fecha(substr((string) $fila['cancelada_en'], 0, 10));
        $cobro     = ValidadorFechas::fecha((string) $fila['fecha_cobro']);
        if ($cancelada === null || $cobro === null) {
            return null;
        }
        return (int) $cancelada->diff($cobro)->format('%r%a');
    }
}
