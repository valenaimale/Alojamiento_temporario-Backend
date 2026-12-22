<?php

namespace App\Validacion;

use App\Log\Evento;
use App\Database\Conexion;

//El reparto del dinero de una estadía: cuánto le queda al propietario, cuánto cobra la plataforma
//y cuánto el administrador (RF-09, RF-13 y RF-19).
//
//Las reglas:
//  - RN-24 (cambiada por el grupo el 22/12/2026): las comisiones de la plataforma y del administrador se calculan
//    siempre sobre el TOTAL cobrado al huésped, discrimine IVA el propietario o no. El IVA (el 21 % incluido en el
//    precio) es un dato para el propietario, que es quien lo paga: sale de su parte y no achica las comisiones.
//    Antes, con IVA discriminado, la base era el neto sin IVA; las liquidaciones viejas conservan esa base.
//  - RN-25 (del contador): el comprobante no tiene valor fiscal. El administrador factura su comisión aparte.
//
//Los importes se calculan en CENTAVOS ENTEROS, nunca en coma flotante: 0,1 + 0,2 no da 0,3 en un float, y acá
//los importes tienen que cerrar al centavo (RNF-22). Los porcentajes se tratan igual, en centésimas de punto:
//el 7,5 % es 750. Al final se vuelve a texto con dos decimales, como lo guarda la base.
class Liquidacion
{
    //Lo que quedó cobrado de una reserva, en pesos: la seña y el saldo confirmados, menos las devoluciones (confirmadas o
    //en camino). En una estadía es todo lo que pagó el huésped; en una cancelada, lo que retuvo la política (#57).
    private const COBRADO = "(SELECT COALESCE(SUM(CASE WHEN g.tipo = 'devolucion' THEN -g.monto_pesos ELSE g.monto_pesos END), 0)
                              FROM pagos g
                              WHERE g.reserva_id = r.id AND ((g.tipo IN ('sena', 'saldo') AND g.estado = 'confirmado')
                                                             OR (g.tipo = 'devolucion' AND g.estado <> 'fallido')))";

    //Las horas que tiene el propietario para darle una excepción al huésped que canceló (decisión #64)
    public const HORAS_EXCEPCION = 48;

    //Una cancelada (o un no-show, que se trata igual: decisión #67) se puede liquidar cuando su devolución ya se
    //confirmó (si no, no se sabe cuánto queda en el contrato) y ya no se espera la excepción del propietario (#64):
    //ya decidió (dio la excepción o decidió no devolver nada: en los dos casos excepcion_en tiene la fecha),
    //pasaron las 48 hs (desde la cancelación, o desde no_show_en), la canceló él, o se canceló antes de que
    //existiera la excepción (cancelada_en en NULL).
    private const CANCELADA_LISTA = "(NOT EXISTS (SELECT 1 FROM pagos d WHERE d.reserva_id = r.id AND d.tipo = 'devolucion' AND d.estado = 'pendiente')
                                     AND (r.excepcion_en IS NOT NULL
                                          OR (r.estado = 'no_show'
                                              AND r.no_show_en <= UTC_TIMESTAMP() - INTERVAL " . self::HORAS_EXCEPCION . " HOUR)
                                          OR (r.estado = 'cancelada'
                                              AND (r.cancelada_por = 'propietario' OR r.cancelada_en IS NULL
                                                   OR r.cancelada_en <= UTC_TIMESTAMP() - INTERVAL " . self::HORAS_EXCEPCION . " HOUR))))";

    //Los estados en los que lo cobrado quedó retenido y se liquida como una cancelación del huésped: la cancelada
    //con retención (#57) y el no-show, que se trata igual, con todo pagado (#67).
    private const RETENIDAS = "r.estado IN ('cancelada', 'no_show')";

    //La estadía que habilita la liquidación: la de la reserva o, si es una extensión, la de la reserva que extiende
    //(#70 y #71: una extensión se liquida apenas se confirma su pago, porque el ingreso de la original ya está
    //registrado, y el egreso se registra siempre en la original). La reserva de pago de un cambio de fechas (RF-27) entra
    //por el ingreso de su original, igual que una extensión: es plata de esa estadía guardada en otra reserva del contrato.
    private const CON_INGRESO = "(e.reserva_id IS NOT NULL
                                  OR EXISTS (SELECT 1 FROM estadias x WHERE x.reserva_id = r.extiende_reserva_id)
                                  OR EXISTS (SELECT 1 FROM estadias x WHERE x.reserva_id = r.cambio_de_reserva_id))";

    //Qué reservas corresponde liquidar, de la más vieja a la más nueva:
    //  - las estadías en las que el huésped ya ingresó. Es cuando el contrato libera la plata que tenía retenida
    //    (plan de la entrega del 80 %, paso 0, punto 3): no se espera al egreso, porque la plata ya es del propietario.
    //    Las extensiones entran por el ingreso de la reserva que extienden (#71);
    //  - las canceladas y los no-shows en los que se retuvo algo (#57 y #67), cuando están listos (CANCELADA_LISTA).
    public static function reservasSinLiquidar(): array
    {
        $consulta = Conexion::obtener()->query(
            "SELECT r.id
             FROM reservas r
             LEFT JOIN estadias e ON e.reserva_id = r.id
             LEFT JOIN liquidaciones q ON q.reserva_id = r.id
             WHERE q.reserva_id IS NULL
               AND ((r.estado IN ('confirmada', 'finalizada') AND " . self::CON_INGRESO . ")
                    OR (" . self::RETENIDAS . " AND " . self::COBRADO . " > 0 AND " . self::CANCELADA_LISTA . "))
             ORDER BY COALESCE(e.ingreso_en, r.fecha_ingreso), r.id"
        );
        return array_map('intval', $consulta->fetchAll(\PDO::FETCH_COLUMN));
    }

    //Lo que se retuvo de una reserva cancelada o de un no-show, y lo máximo que el propietario puede devolverle como
    //excepción (#65): lo que le tocaría a él en la liquidación, así el administrador y la plataforma cobran siempre
    //su comisión. Devuelve ['retenido' => '25500.00', 'maximo' => '19762.50'], o null si la reserva no existe.
    public static function retenidoYMaximo(int $reservaId): ?array
    {
        $datos = self::datos($reservaId);
        if ($datos === false) {
            return null;
        }
        $centavos = self::aCentesimas((string) $datos['cobrado']);
        if ($centavos <= 0) {
            return ['retenido' => '0.00', 'maximo' => '0.00'];
        }
        return ['retenido' => self::aPesos($centavos), 'maximo' => self::repartoDe($datos)['importe_propietario']];
    }

    //Calcula y guarda la liquidación de una reserva. Devuelve su id, o null si no correspondía
    //(la reserva no existe, el huésped nunca ingresó, se canceló sin retener nada, la cancelada o el no-show todavía
    //no están listos, o ya estaba liquidada). Una cancelada y un no-show se reparten igual que una estadía (#57 y #67),
    //pero sobre lo que se retuvo, y si el propietario le dio una excepción al huésped, sale de su parte (#65).
    //Es idempotente: el índice único de reserva_id garantiza que una estadía se liquide una sola vez,
    //aunque el script y el backoffice la pidan al mismo tiempo.
    public static function generar(int $reservaId): ?int
    {
        $pdo = Conexion::obtener();
        $datos = self::datos($reservaId);
        //lo retenido de una cancelada o de un no-show: se liquida lo cobrado, y recién cuando ya no se espera la excepción
        $retenida = $datos !== false && in_array($datos['estado'], ['cancelada', 'no_show'], true);
        if ($datos === false || ($retenida && (self::aCentesimas((string) $datos['cobrado']) <= 0 || !$datos['lista']))) {
            return null;
        }

        $cobraIva = (bool) $datos['cobra_iva'];
        $reparto = self::repartoDe($datos);
        //la excepción sale de la parte del propietario, nunca de más (si cambió un porcentaje, se recorta)
        $excepcion = $datos['excepcion'] === null ? 0 : min(self::aCentesimas((string) $datos['excepcion']), self::aCentesimas($reparto['importe_propietario']));
        $reparto['excepcion'] = self::aPesos($excepcion);
        $reparto['importe_propietario'] = self::aPesos(self::aCentesimas($reparto['importe_propietario']) - $excepcion);

        //RN-16, "no se liquida lo que todavía no se cobró": si falta parte del saldo, la liquidación se calcula
        //igual pero queda retenida, y el propietario ve cuánto falta.
        //Desde la decisión #25 de docs/pagos-decisiones.md (no se registra el ingreso sin el saldo pago) esto
        //casi no debería pasar: queda como red de seguridad para las estadías registradas antes de esa regla
        //y para cualquier caso en el que lo cobrado no llegue al total de la reserva.
        //Una cancelada y un no-show nunca están en deuda: lo que se retuvo es todo lo que les corresponde.
        $estado = !$retenida && self::aCentesimas((string) $datos['cobrado']) < self::aCentesimas((string) $datos['importe_total'])
            ? 'retenida_por_deuda'
            : 'pendiente';

        try {
            $insercion = $pdo->prepare(
                'INSERT INTO liquidaciones (reserva_id, propietario_id, administrador_id, cobra_iva,
                                            importe_cobrado, porcentaje_iva, importe_iva, base_comisiones,
                                            porcentaje_comision_plataforma, comision_plataforma,
                                            porcentaje_comision_administrador, comision_administrador, excepcion,
                                            importe_propietario, estado, creado_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insercion->execute([
                $reservaId,
                $datos['propietario_id'],
                $datos['administrador_id'],
                $cobraIva ? 1 : 0,
                $reparto['importe_cobrado'],
                $reparto['porcentaje_iva'],
                $reparto['importe_iva'],
                $reparto['base_comisiones'],
                $reparto['porcentaje_comision_plataforma'],
                $reparto['comision_plataforma'],
                $reparto['porcentaje_comision_administrador'],
                $reparto['comision_administrador'],
                $reparto['excepcion'],
                $reparto['importe_propietario'],
                $estado,
                //"Ahora" en UTC calculado en PHP, como en el resto del back: la base local puede tener otra zona horaria
                (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {   //clave duplicada: otro proceso la liquidó primero
                return null;
            }
            throw $e;
        }

        $liquidacionId = (int) $pdo->lastInsertId();
        Evento::registrar('liquidacion.generada', ['reserva_id' => $reservaId, 'usuario_id' => (int) $datos['propietario_id']], [
            'liquidacion_id' => $liquidacionId, 'estado' => $estado, 'importe_cobrado' => $reparto['importe_cobrado'],
            'importe_propietario' => $reparto['importe_propietario'],
        ]);
        return $liquidacionId;
    }

    //Lo que hace falta para liquidar una reserva, o false si no se puede liquidar (no existe, o no es una estadía con
    //ingreso, ni una cancelada, ni un no-show). 'lista': si es una cancelada o un no-show, si ya está lista para
    //liquidarse (CANCELADA_LISTA).
    //La condición fiscal y los porcentajes se leen AHORA y se guardan en la liquidación: si el propietario
    //cambia de categoría o renegocia la comisión, las liquidaciones ya hechas no se mueven.
    //Si la unidad dejó de tener administrador, no hay comisión que pagarle (el LEFT JOIN la deja en NULL).
    private static function datos(int $reservaId): array|false
    {
        $consulta = Conexion::obtener()->prepare(
            //importe_total: lo que la reserva tiene que cobrar en su propia reserva del contrato (sin lo pagado en las
            //reservas de pago de sus cambios de fecha, que se liquidan aparte)
            "SELECT r.estado, " . CambioDeFechas::importePropio('r') . " AS importe_total, r.excepcion, u.propietario_id, p.cobra_iva,
                    a.administrador_id, a.porcentaje_comision,
                    " . self::COBRADO . " AS cobrado, " . self::CANCELADA_LISTA . " AS lista
             FROM reservas r
             JOIN unidades u ON u.id = r.unidad_id
             JOIN propietarios p ON p.usuario_id = u.propietario_id
             LEFT JOIN estadias e ON e.reserva_id = r.id
             LEFT JOIN administraciones a ON a.unidad_id = u.id
             WHERE r.id = ? AND ((r.estado IN ('confirmada', 'finalizada') AND " . self::CON_INGRESO . ") OR " . self::RETENIDAS . ")"
        );
        $consulta->execute([$reservaId]);
        return $consulta->fetch();
    }

    //El reparto de lo cobrado con los porcentajes de hoy (calcular), para la fila que devuelve datos()
    private static function repartoDe(array $datos): array
    {
        return self::calcular(
            self::aPesos(self::aCentesimas((string) $datos['cobrado'])),
            (bool) $datos['cobra_iva'],
            self::parametro('iva'),
            self::parametro('comision_plataforma'),
            $datos['porcentaje_comision'] === null ? null : (string) $datos['porcentaje_comision']
        );
    }

    //El reparto de un importe cobrado, con los porcentajes como texto ("21", "7.5", "15.00").
    //$porcentajeAdministrador en null = unidad de autogestión, sin comisión de administrador.
    //Devuelve todos los importes como texto con dos decimales, listos para guardar.
    //
    //Ejemplo: $425.000 cobrados a una propietaria que discrimina IVA, con el 7,5 % de la plataforma y el 10 % del
    //administrador, dan $425.000 de base, $31.875 y $42.500 de comisiones y $350.625 para la propietaria, que
    //incluyen los $73.760,33 de IVA que ella tiene que pagar.
    public static function calcular(
        string $importeCobrado,
        bool $cobraIva,
        string $porcentajeIva,
        string $porcentajePlataforma,
        ?string $porcentajeAdministrador
    ): array {
        $cobrado = self::aCentesimas($importeCobrado);

        //El IVA viene incluido en el precio: el neto es el total dividido 1,21 (con el IVA al 21 %), y el IVA se
        //calcula por resta. Es solo informativo para el propietario: las comisiones van sobre el total (RN-24).
        $neto = $cobraIva
            ? self::dividir($cobrado * 10000, 10000 + self::aCentesimas($porcentajeIva))
            : $cobrado;
        $iva = $cobrado - $neto;
        $base = $cobrado;

        $comisionPlataforma = self::dividir($base * self::aCentesimas($porcentajePlataforma), 10000);
        $comisionAdministrador = $porcentajeAdministrador === null
            ? 0
            : self::dividir($base * self::aCentesimas($porcentajeAdministrador), 10000);

        return [
            'importe_cobrado'                   => self::aPesos($cobrado),
            'porcentaje_iva'                    => $cobraIva ? $porcentajeIva : '0',
            'importe_iva'                       => self::aPesos($iva),
            'base_comisiones'                   => self::aPesos($base),
            'porcentaje_comision_plataforma'    => $porcentajePlataforma,
            'comision_plataforma'               => self::aPesos($comisionPlataforma),
            'porcentaje_comision_administrador' => $porcentajeAdministrador,
            'comision_administrador'            => self::aPesos($comisionAdministrador),
            'importe_propietario'               => self::aPesos($cobrado - $comisionPlataforma - $comisionAdministrador),
        ];
    }

    //Cuánto falta cobrar de una reserva, como texto, o null si está todo cobrado.
    //Es el motivo por el que una liquidación queda retenida (RN-16). Una cancelada y un no-show no deben nada:
    //lo que se retuvo es todo lo que les corresponde ($retenida).
    public static function faltante(string $importeTotal, string $importeCobrado, bool $retenida = false): ?string
    {
        $falta = self::aCentesimas($importeTotal) - self::aCentesimas($importeCobrado);
        return !$retenida && $falta > 0 ? self::aPesos($falta) : null;
    }

    //Reparte en wei lo que le queda a la reserva en el contrato ($disponibleWei), en la misma proporción que los pesos
    //de la liquidación (decisión #59). $importes: ['propietario' => '363533.05', 'administrador' => ..., 'plataforma' => ...],
    //que suman el importe cobrado. Cada parte se redondea para abajo y lo que sobra del redondeo (unos pocos wei) va a la
    //plataforma (o al propietario, si la plataforma no cobra comisión), así la suma da exactamente $disponibleWei:
    //el contrato nunca recibe un pedido de más, y no quedan restos trabados en él.
    //Devuelve las mismas claves con su monto en wei, como texto.
    public static function repartirWei(string $disponibleWei, array $importes): array
    {
        $total = 0;
        foreach ($importes as $importe) {
            $total += self::aCentesimas((string) $importe);
        }
        if ($total <= 0 || bccomp($disponibleWei, '0', 0) <= 0) {
            return array_map(fn () => '0', $importes);
        }
        $resto = self::aCentesimas((string) ($importes['plataforma'] ?? '0')) > 0 ? 'plataforma' : 'propietario';
        $repartido = '0';
        $wei = [];
        foreach ($importes as $quien => $importe) {
            if ($quien === $resto) {
                continue;
            }
            $wei[$quien] = bcdiv(bcmul($disponibleWei, (string) self::aCentesimas((string) $importe), 0), (string) $total, 0);
            $repartido = bcadd($repartido, $wei[$quien], 0);
        }
        $wei[$resto] = bcsub($disponibleWei, $repartido, 0);
        return array_merge(array_map(fn () => '0', $importes), $wei);//en el mismo orden que $importes
    }

    //Un parámetro global de la plataforma, como texto. Si falta, la liquidación no se puede calcular.
    private static function parametro(string $clave): string
    {
        $consulta = Conexion::obtener()->prepare('SELECT valor FROM parametros WHERE clave = ?');
        $consulta->execute([$clave]);
        $valor = $consulta->fetchColumn();
        if ($valor === false || !is_numeric($valor) || (float) $valor < 0) {
            throw new \RuntimeException("Falta el parámetro $clave (o no es un número positivo)");
        }
        return (string) $valor;
    }

    //"425000.00" → 42500000 (centavos). También sirve para los porcentajes: "7.5" → 750 (centésimas de punto).
    //Se parte el texto en vez de multiplicar por 100 en coma flotante, así "0.07" no termina en 6 centavos.
    private static function aCentesimas(string $numero): int
    {
        [$entera, $decimal] = array_pad(explode('.', trim($numero), 2), 2, '0');
        $decimal = substr(str_pad($decimal, 2, '0'), 0, 2);
        $negativo = str_starts_with($entera, '-');
        $centesimas = (int) ltrim($entera, '+-') * 100 + (int) $decimal;
        return $negativo ? -$centesimas : $centesimas;
    }

    //42500000 (centavos) → "425000.00", el formato con el que la base guarda los importes
    private static function aPesos(int $centavos): string
    {
        return sprintf('%s%d.%02d', $centavos < 0 ? '-' : '', intdiv(abs($centavos), 100), abs($centavos) % 100);
    }

    //División entera con el medio para arriba, sin coma flotante: dividir(7, 2) da 4 y dividir(5, 2) da 3
    private static function dividir(int $numerador, int $divisor): int
    {
        return intdiv($numerador * 2 + $divisor, $divisor * 2);
    }
}
