<?php

namespace App\Repository;

use App\Database\Conexion;

//Las consultas sobre la tabla pagos: cada fila es un intento de pago de una reserva (confirmado o fallido),
//con la transacción de la red que lo respalda.
class PagoRepository
{
    //El pago que ya usó esa transacción, como ['reserva_id', 'estado'], o null si nadie la usó todavía
    public static function porTxHash(string $txHash): ?array
    {
        $consulta = Conexion::obtener()->prepare('SELECT reserva_id, estado FROM pagos WHERE tx_hash = ? LIMIT 1');
        $consulta->execute([$txHash]);
        $pago = $consulta->fetch();
        return $pago === false ? null : $pago;
    }

    //Guarda un intento de pago. $confirmadoEn: el momento en que se confirmó, o null si falló.
    //Si otra petición guardó la misma transacción al mismo tiempo, MySQL lanza el error 23000 (tx_hash es único).
    public static function anotar(int $reservaId, string $tipo, string $montoPesos, string $montoWei, string $pesosPorEth,
                                  string $billetera, int $red, string $txHash, string $estado, string $creadoEn, ?string $confirmadoEn): void
    {
        Conexion::obtener()->prepare(
            'INSERT INTO pagos (reserva_id, tipo, monto_pesos, monto_wei, pesos_por_eth, billetera, red, tx_hash, estado, creado_en, confirmado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$reservaId, $tipo, $montoPesos, $montoWei, $pesosPorEth, $billetera, $red, $txHash, $estado, $creadoEn, $confirmadoEn]);
    }

    //Lo que el huésped pagó de verdad por la reserva: sus pagos confirmados de los tipos pedidos ('sena', 'saldo'), en
    //orden, con lo que necesita Devolucion para calcular cuánto devolverle y a qué billetera
    public static function confirmadosDelHuesped(int $reservaId, array $tipos): array
    {
        $marcas = implode(', ', array_fill(0, count($tipos), '?'));
        $consulta = Conexion::obtener()->prepare(
            "SELECT tipo, monto_pesos, monto_wei, pesos_por_eth, billetera FROM pagos
             WHERE reserva_id = ? AND estado = 'confirmado' AND tipo IN ($marcas)
             ORDER BY id"
        );
        $consulta->execute([$reservaId, ...$tipos]);
        return $consulta->fetchAll();
    }

    //Anota una devolución al huésped como pendiente, todavía sin transacción (la manda después CancelacionService; si
    //la red falla, la reintenta scripts/reintentar-devoluciones.php). $devolucion: la de Devolucion. Devuelve su id.
    public static function anotarDevolucionPendiente(int $reservaId, array $devolucion, int $red, string $creadoEn): int
    {
        $pdo = Conexion::obtener();
        $pdo->prepare(
            "INSERT INTO pagos (reserva_id, tipo, monto_pesos, monto_wei, pesos_por_eth, billetera, red, tx_hash, estado, creado_en)
             VALUES (?, 'devolucion', ?, ?, ?, ?, ?, NULL, 'pendiente', ?)"
        )->execute([
            $reservaId, $devolucion['devolucion'], $devolucion['devolucion_wei'], $devolucion['pesos_por_eth'],
            strtolower($devolucion['billetera']), $red, $creadoEn,
        ]);
        return (int) $pdo->lastInsertId();
    }

    //Cuánto se le devolvió (o se le está devolviendo) al huésped al cancelar: las devoluciones de la reserva que no
    //fallaron, en pesos ("8000.00"; "0.00" si no hubo). No incluye la excepción del propietario, que sale aparte.
    public static function devueltoAlHuesped(int $reservaId): string
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT COALESCE(SUM(monto_pesos), 0) FROM pagos WHERE reserva_id = ? AND tipo = 'devolucion' AND estado <> 'fallido'"
        );
        $consulta->execute([$reservaId]);
        return bcadd((string) $consulta->fetchColumn(), '0', 2);
    }

    //Anota la transacción con la que salió una devolución: confirmada (con el momento) o todavía pendiente
    public static function anotarEnvio(int $pagoId, string $txHash, bool $confirmada, string $ahora): void
    {
        Conexion::obtener()->prepare('UPDATE pagos SET tx_hash = ?, estado = ?, confirmado_en = ? WHERE id = ?')->execute([
            strtolower($txHash), $confirmada ? 'confirmado' : 'pendiente', $confirmada ? $ahora : null, $pagoId,
        ]);
    }
}
