<?php

namespace App\Validacion;

use App\Database\Conexion;
use App\Log\Evento;

//Cierra solas las estadías que ya terminaron y a las que nadie les registró el egreso. Una reserva pasa a
//'finalizada' cuando el operador registra la salida (EstadiasController); si se olvida, la reserva quedaba
//'confirmada' para siempre: el huésped la seguía viendo en "Próximas" y con el botón "Extender estadía", aunque
//extender noches que ya pasaron no se puede.
//Regla: al día siguiente de la salida (la de la reserva o la de su última extensión paga, en hora de Argentina), una
//reserva confirmada con el ingreso registrado y sin egreso pasa a 'finalizada', igual que sus extensiones y la reserva
//de pago de un cambio de fechas. El operador tiene todo el día de la salida para registrarla él. La estadía queda sin
//egreso (egreso_en en NULL): se sabe que se fue, pero no a qué hora ni cómo dejó la unidad.
//Es el equivalente del no-show (NoShow), que cierra las que no registraron el ingreso.
class FinDeEstadia
{
    //Las reservas a cerrar hoy, de la más vieja a la más nueva: [['id', 'unidad_nombre', 'huesped_nombre', 'salida'], ...]
    //$hoy: AAAA-MM-DD en Argentina (por defecto, hoy).
    public static function vencidas(?string $hoy = null): array
    {
        $hoy ??= ValidadorFechas::hoy()->format('Y-m-d');
        $consulta = Conexion::obtener()->prepare(
            "SELECT * FROM (
                 SELECT r.id, u.nombre AS unidad_nombre, h.nombre AS huesped_nombre,
                        GREATEST(r.fecha_egreso, COALESCE((SELECT MAX(x.fecha_egreso) FROM reservas x
                                                           WHERE x.extiende_reserva_id = r.id AND x.estado = 'confirmada'),
                                                          r.fecha_egreso)) AS salida
                 FROM reservas r
                 JOIN estadias e ON e.reserva_id = r.id
                 JOIN unidades u ON u.id = r.unidad_id
                 JOIN usuarios h ON h.id = r.huesped_id
                 WHERE r.estado = 'confirmada'
                   AND r.extiende_reserva_id IS NULL
                   AND r.cambio_de_reserva_id IS NULL
                   AND e.ingreso_en IS NOT NULL
                   AND e.egreso_en IS NULL
             ) candidatas
             WHERE salida < ?
             ORDER BY salida, id"
        );
        $consulta->execute([$hoy]);
        return $consulta->fetchAll();
    }

    //Cierra las vencidas y devuelve las que cerró. Cada una en su transacción, con la reserva trabada y vuelta a mirar:
    //si el operador registró el egreso justo antes, ya no está confirmada y no se toca.
    public static function cerrar(?string $hoy = null): array
    {
        $cerradas = [];
        foreach (self::vencidas($hoy) as $reserva) {
            $id = (int) $reserva['id'];
            $cerro = Conexion::enTransaccion(function (\PDO $pdo) use ($id): bool {
                $consulta = $pdo->prepare(
                    "SELECT r.estado, e.egreso_en FROM reservas r JOIN estadias e ON e.reserva_id = r.id WHERE r.id = ? FOR UPDATE"
                );
                $consulta->execute([$id]);
                $fila = $consulta->fetch();
                if ($fila === false || $fila['estado'] !== 'confirmada' || $fila['egreso_en'] !== null) {
                    return false;
                }
                //la original, sus extensiones pagas y la reserva de pago de un cambio de fechas: igual que el egreso a mano
                $pdo->prepare(
                    "UPDATE reservas SET estado = 'finalizada'
                     WHERE estado = 'confirmada' AND (id = ? OR extiende_reserva_id = ? OR cambio_de_reserva_id = ?)"
                )->execute([$id, $id, $id]);
                return true;
            });
            if ($cerro) {
                Evento::registrar('reserva.finalizada_sola', ['reserva_id' => $id], ['salida' => $reserva['salida']]);
                $cerradas[] = $reserva;
            }
        }
        return $cerradas;
    }
}
