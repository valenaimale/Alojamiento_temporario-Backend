<?php

namespace App\Mail;

use App\Config\Config;
use App\Log\Log;

//Avisa por mail que se aplicó un cambio de fechas de una reserva (RF-27, docs/api/cambio-de-fechas.md): al huésped
//(las fechas nuevas y la plata) y al propietario (las fechas nuevas).
//Regla: nunca lanza excepciones (si el mail falla, el cambio ya quedó aplicado y la respuesta no tiene que fallar).
class CambioDeFechasMail
{
    //"Cambiaste las fechas de tu reserva en Cabaña del Mar". $pagadoAhora: lo que pagó en el momento ("0.00" si nada);
    //$saldo: lo que le queda por pagar del saldo; $fechaCobro: hasta cuándo pagarlo (null si no queda saldo).
    public static function alHuesped(array $huesped, string $unidad, string $ingreso, string $egreso, string $total,
                                     string $pagadoAhora, string $saldo, ?string $fechaCobro): void
    {
        $plata = bccomp($pagadoAhora, '0', 2) > 0
            ? 'Recibimos el pago de ' . self::pesos($pagadoAhora) . '.'
            : '';
        $plata .= bccomp($saldo, '0', 2) > 0 && $fechaCobro !== null
            ? ' Te queda un saldo de ' . self::pesos($saldo) . ', que podés pagar hasta el ' . self::dia($fechaCobro) . ' inclusive.'
            : ' Tu reserva no tiene saldo pendiente.';
        self::avisar(
            $huesped,
            "Cambiaste las fechas de tu reserva en $unidad",
            "Tu estadía en $unidad ahora es del " . self::dia($ingreso) . ' al ' . self::dia($egreso)
                . '. El total de la reserva queda en ' . self::pesos($total) . '. ' . trim($plata),
            '/vistas/homes/index-huesped.html',
            'Ver mis reservas'
        );
    }

    //"Un huésped cambió las fechas de su reserva en Cabaña del Mar"
    public static function alPropietario(array $propietario, string $unidad, string $huesped, string $ingresoAnterior,
                                         string $egresoAnterior, string $ingreso, string $egreso): void
    {
        self::avisar(
            $propietario,
            "Un huésped cambió las fechas de su reserva en $unidad",
            "$huesped cambió su reserva en $unidad: era del " . self::dia($ingresoAnterior) . ' al ' . self::dia($egresoAnterior)
                . ' y ahora es del ' . self::dia($ingreso) . ' al ' . self::dia($egreso)
                . '. El calendario de la unidad ya muestra las fechas nuevas.',
            '/vistas/homes/index-propietario.html',
            'Ver mis alojamientos'
        );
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

    //Arma el mail (HTML y texto plano) y lo manda; si falla, lo deja en el log.
    //Los nombres los escribieron personas: en el HTML van escapados.
    private static function avisar(array $usuario, string $asunto, string $texto, string $pagina, string $boton): void
    {
        try {
            $nombre = htmlspecialchars($usuario['nombre'], ENT_QUOTES, 'UTF-8');
            $textoHtml = htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
            $enlace = Config::obtener('app.url_front') . $pagina;
            $botonHtml = "<p><a href=\"{$enlace}\" style=\"display:inline-block;padding:12px 20px;border-radius:6px;background-color:#1f6f54;color:#ffffff;font-weight:bold;text-decoration:none\">{$boton}</a></p>";

            $html = "<p>¡Hola, {$nombre}!</p><p>{$textoHtml}</p>{$botonHtml}";
            $textoPlano = "¡Hola, {$usuario['nombre']}!\n\n{$texto}\n\n{$boton}: {$enlace}";

            EnviadorMail::enviar($usuario['mail'], $usuario['nombre'], $asunto, $html, $textoPlano);
        } catch (\Throwable $e) {
            Log::error('No se pudo enviar el aviso del cambio de fechas', $e, ['usuario_id' => $usuario['id'] ?? null]);
        }
    }
}
