<?php

namespace App\Mail;

use App\Config\Config;
use App\Database\Conexion;
use App\Log\Log;
use App\Validacion\ComprobanteLiquidacion;

//El aviso por mail de una liquidación pagada: cuando la transacción de liquidar() se confirma en la red, le escribe
//al propietario (lo que recibió) y al administrador de la unidad, si tiene (su comisión). Los dos mails dicen por
//qué se liquidó: una estadía, o lo que se retuvo de una cancelación del huésped, de una cancelación por saldo impago
//o de un no-show. En esos casos cuentan también cuánto había pagado el huésped y cuánto se le devolvió, así la
//cuenta cierra: lo pagado = lo devuelto + lo que se repartió.
//Regla, como en los demás mails: nunca lanza excepciones. La liquidación ya quedó pagada; si el mail falla, queda
//en el log.
class LiquidacionMail
{
    //Avisa la liquidación pagada de la reserva $reservaId a quienes cobraron
    public static function avisarPago(int $reservaId): void
    {
        try {
            $fila = self::datos($reservaId);
            if ($fila === null) {
                return;
            }
            foreach (self::mensajes($fila) as $mensaje) {
                self::enviar($mensaje);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar la liquidación pagada', $e, ['reserva_id' => $reservaId]);
        }
    }

    //Los mails a mandar, sin mandarlos (para probar los textos): [['usuario' => [...], 'asunto', 'texto', 'pagina', 'boton']]
    //$fila: la de datos().
    public static function mensajes(array $fila): array
    {
        $unidad = $fila['unidad'];
        $estadia = "la reserva n.º {$fila['reserva_id']} de $unidad, del " . self::dia($fila['fecha_ingreso'])
            . ' al ' . self::dia($fila['fecha_egreso']);
        $motivo = self::motivo($fila);
        $cuentas = self::cuentas($fila);
        $transaccion = ComprobanteLiquidacion::enlaceDeTransaccion($fila['tx_hash'], $fila['tx_red'] === null ? null : (int) $fila['tx_red']);
        $enLaRed = $transaccion === null ? '' : " Podés ver la transacción en BaseScan: $transaccion";

        $mensajes = [[
            'usuario' => ['id' => (int) $fila['propietario_id'], 'nombre' => $fila['propietario'], 'mail' => $fila['propietario_mail']],
            'asunto'  => "Te pagamos la liquidación de $unidad",
            'texto'   => "Te pagamos la liquidación de $estadia. Motivo: $motivo.$cuentas"
                . ' Recibiste ' . self::pesos($fila['importe_propietario']) . ' en tu billetera de cobro.' . $enLaRed,
            'pagina'  => '/vistas/liquidaciones/mis-liquidaciones.html',
            'boton'   => 'Ver mis liquidaciones',
        ]];
        if ($fila['administrador_id'] !== null && bccomp((string) $fila['comision_administrador'], '0', 2) > 0) {
            $mensajes[] = [
                'usuario' => ['id' => (int) $fila['administrador_id'], 'nombre' => $fila['administrador'], 'mail' => $fila['administrador_mail']],
                'asunto'  => "Te pagamos la comisión de $unidad",
                'texto'   => "Te pagamos tu comisión por $estadia. Motivo: $motivo.$cuentas"
                    . ' Recibiste ' . self::pesos($fila['comision_administrador']) . ' en tu billetera de cobro.' . $enLaRed,
                'pagina'  => '/vistas/liquidaciones/comisiones.html',
                'boton'   => 'Ver mis comisiones',
            ];
        }
        return $mensajes;
    }

    //Por qué se liquidó, como lo lee una persona
    public static function motivo(array $fila): string
    {
        return match (true) {
            $fila['reserva_estado'] === 'no_show'                                     => 'el huésped no se presentó, y se reparte lo que se le retuvo',
            $fila['reserva_estado'] === 'cancelada' && $fila['cancelada_por'] === 'plataforma'
                                                                                      => 'la reserva se canceló porque el huésped no pagó el saldo a tiempo, y se reparte lo que se le retuvo',
            $fila['reserva_estado'] === 'cancelada' && $fila['cancelada_por'] === 'propietario'
                                                                                      => 'el propietario canceló la reserva, y se reparte lo que se retuvo',
            $fila['reserva_estado'] === 'cancelada'                                   => 'el huésped canceló la reserva, y se reparte lo que se le retuvo según la política de cancelación',
            $fila['extiende_reserva_id'] !== null                                     => 'las noches extra de una estadía',
            $fila['cambio_de_reserva_id'] !== null                                    => 'lo pagado al cambiar las fechas de una reserva',
            default                                                                   => 'el huésped ingresó a la estadía',
        };
    }

    //En una cancelación o un no-show: cuánto pagó el huésped, cuánto se le devolvió y cuánto se repartió.
    //En una estadía no hace falta (se reparte todo lo que pagó): devuelve ''.
    private static function cuentas(array $fila): string
    {
        if (!in_array($fila['reserva_estado'], ['cancelada', 'no_show'], true)) {
            return '';
        }
        $texto = ' El huésped había pagado ' . self::pesos($fila['pagado_huesped']) . '.';
        if (bccomp((string) $fila['devuelto_huesped'], '0', 2) > 0) {
            $texto .= ' Se le devolvieron ' . self::pesos($fila['devuelto_huesped']) . '.';
        }
        $texto .= ' Se retuvieron ' . self::pesos($fila['importe_cobrado']) . '.';
        if (bccomp((string) $fila['excepcion'], '0', 2) > 0) {
            $texto .= ' De eso, el propietario le devolvió ' . self::pesos($fila['excepcion']) . ' como excepción.';
        }
        return $texto;
    }

    //La liquidación pagada de la reserva, con lo que hace falta para los dos mails, o null si no hay
    private static function datos(int $reservaId): ?array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT q.reserva_id, q.importe_cobrado, q.importe_propietario, q.comision_administrador, q.excepcion, q.administrador_id,
                    r.estado AS reserva_estado, r.cancelada_por, r.extiende_reserva_id, r.cambio_de_reserva_id,
                    r.fecha_ingreso, r.fecha_egreso, u.nombre AS unidad,
                    q.propietario_id, pu.nombre AS propietario, pu.mail AS propietario_mail,
                    au.nombre AS administrador, au.mail AS administrador_mail,
                    (SELECT COALESCE(SUM(g.monto_pesos), 0) FROM pagos g
                      WHERE g.reserva_id = r.id AND g.tipo IN ('sena', 'saldo') AND g.estado = 'confirmado') AS pagado_huesped,
                    (SELECT COALESCE(SUM(g.monto_pesos), 0) FROM pagos g
                      WHERE g.reserva_id = r.id AND g.tipo = 'devolucion' AND g.estado <> 'fallido') AS devuelto_huesped,
                    (SELECT MAX(g.tx_hash) FROM pagos g WHERE g.reserva_id = r.id AND g.tipo = 'liquidacion' AND g.estado = 'confirmado') AS tx_hash,
                    (SELECT MAX(g.red) FROM pagos g WHERE g.reserva_id = r.id AND g.tipo = 'liquidacion' AND g.estado = 'confirmado') AS tx_red
             FROM liquidaciones q
             JOIN reservas r ON r.id = q.reserva_id
             JOIN unidades u ON u.id = r.unidad_id
             JOIN usuarios pu ON pu.id = q.propietario_id
             LEFT JOIN usuarios au ON au.id = q.administrador_id
             WHERE q.reserva_id = ? AND q.estado = 'pagada'"
        );
        $consulta->execute([$reservaId]);
        $fila = $consulta->fetch();
        return $fila === false ? null : $fila;
    }

    //Arma el mail (HTML y texto plano) y lo manda; si falla, lo deja en el log y sigue con el próximo.
    //Los nombres los escribieron personas: en el HTML van escapados.
    private static function enviar(array $mensaje): void
    {
        $usuario = $mensaje['usuario'];
        try {
            $nombre = htmlspecialchars($usuario['nombre'], ENT_QUOTES, 'UTF-8');
            $textoHtml = htmlspecialchars($mensaje['texto'], ENT_QUOTES, 'UTF-8');
            $enlace = Config::obtener('app.url_front') . $mensaje['pagina'];
            $boton = $mensaje['boton'];
            $botonHtml = "<p><a href=\"{$enlace}\" style=\"display:inline-block;padding:12px 20px;border-radius:6px;background-color:#1f6f54;color:#ffffff;font-weight:bold;text-decoration:none\">{$boton}</a></p>";

            $html = "<p>¡Hola, {$nombre}!</p><p>{$textoHtml}</p>{$botonHtml}";
            $textoPlano = "¡Hola, {$usuario['nombre']}!\n\n{$mensaje['texto']}\n\n{$boton}: {$enlace}";

            EnviadorMail::enviar($usuario['mail'], $usuario['nombre'], $mensaje['asunto'], $html, $textoPlano);
        } catch (\Throwable $e) {
            Log::error('No se pudo enviar el aviso de la liquidación pagada', $e, ['usuario_id' => $usuario['id'] ?? null]);
        }
    }

    //"2026-12-05" → "05/12/2026"
    private static function dia(string $fecha): string
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha)->format('d/m/Y');
    }

    //"42000.00" → "$42.000,00"
    private static function pesos(string $monto): string
    {
        return '$' . number_format((float) $monto, 2, ',', '.');
    }
}
