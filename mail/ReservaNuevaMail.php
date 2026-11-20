<?php

namespace App\Mail;

use App\Config\Config;
use App\Database\Conexion;
use App\Log\Log;

//Le avisa al propietario, y al administrador de la unidad si tiene uno, que entró una reserva nueva: se confirmó el pago
//de la seña (plan de la entrega del 28/11). Antes el propietario se enteraba solo si entraba a ver el calendario.
//En una reserva grupal las unidades pueden ser de dueños distintos: sale UN mail por persona, con sus unidades del grupo
//(el administrador que arma la grupal recibe uno con todas las que administra).
//Regla: nunca lanza excepciones (si el mail falla, el pago ya quedó registrado y la respuesta no tiene que fallar).
class ReservaNuevaMail
{
    //Avisa las reservas recién confirmadas ($reservaIds: una sola, o todas las de un grupo)
    public static function avisar(array $reservaIds): void
    {
        try {
            if ($reservaIds === []) {
                return;
            }
            $marcas = implode(', ', array_fill(0, count($reservaIds), '?'));
            $consulta = Conexion::obtener()->prepare(
                "SELECT r.id, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas, r.importe_total, r.importe_sena, r.monto_faltante,
                        u.nombre AS unidad, h.nombre AS huesped,
                        p.id AS propietario_id, p.nombre AS propietario_nombre, p.mail AS propietario_mail,
                        ad.id AS administrador_id, ad.nombre AS administrador_nombre, ad.mail AS administrador_mail
                 FROM reservas r
                 JOIN unidades u ON u.id = r.unidad_id
                 JOIN usuarios h ON h.id = r.huesped_id
                 JOIN usuarios p ON p.id = u.propietario_id
                 LEFT JOIN administraciones a ON a.unidad_id = u.id
                 LEFT JOIN usuarios ad ON ad.id = a.administrador_id
                 WHERE r.id IN ($marcas)
                 ORDER BY r.id"
            );
            $consulta->execute(array_values($reservaIds));
            foreach (self::destinatarios($consulta->fetchAll()) as $destinatario) {
                self::mandar($destinatario);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar la reserva nueva', $e, ['reservas' => $reservaIds]);
        }
    }

    //A quién se le escribe y con qué reservas: un elemento por persona, con 'usuario' (id, nombre, mail), 'rol'
    //('propietario' o 'administrador') y 'reservas' (las filas de sus unidades). Si alguien es propietario de una unidad
    //y administrador de otra del mismo grupo, recibe un solo mail. Sin base: se prueba sola.
    public static function destinatarios(array $filas): array
    {
        $porPersona = [];
        foreach ($filas as $fila) {
            foreach (['propietario', 'administrador'] as $rol) {
                $id = $fila["{$rol}_id"] ?? null;
                if ($id === null) {
                    continue;//la unidad no tiene administrador
                }
                $id = (int) $id;
                $porPersona[$id] ??= [
                    'usuario'  => ['id' => $id, 'nombre' => $fila["{$rol}_nombre"], 'mail' => $fila["{$rol}_mail"]],
                    'rol'      => $rol,
                    'reservas' => [],
                ];
                if (!in_array($fila, $porPersona[$id]['reservas'], true)) {
                    $porPersona[$id]['reservas'][] = $fila;
                }
            }
        }
        return array_values($porPersona);
    }

    //Arma y manda el mail de una persona. El nombre del huésped y de las unidades los escribieron personas: van escapados.
    private static function mandar(array $destinatario): void
    {
        $reservas = $destinatario['reservas'];
        $primera = $reservas[0];
        $huesped = $primera['huesped'];
        $unidades = implode(', ', array_column($reservas, 'unidad'));
        $asunto = count($reservas) === 1 ? "Nueva reserva en {$primera['unidad']}" : "Nueva reserva grupal: $unidades";

        $lineas = [];
        foreach ($reservas as $reserva) {
            $pagoTotal = $reserva['monto_faltante'] !== null && bccomp((string) $reserva['monto_faltante'], '0', 2) === 0;
            $lineas[] = "{$reserva['unidad']}: del " . self::dia($reserva['fecha_ingreso']) . ' al ' . self::dia($reserva['fecha_egreso'])
                . ", {$reserva['cantidad_personas']} " . ((int) $reserva['cantidad_personas'] === 1 ? 'persona' : 'personas')
                . '. Total ' . self::pesos($reserva['importe_total'])
                . ($pagoTotal ? ', ya pagado entero.' : ', seña cobrada ' . self::pesos($reserva['importe_sena']) . '.');
        }
        $intro = "$huesped pagó la seña y la reserva quedó confirmada. Las noches ya están ocupadas en el calendario.";
        $cierre = $destinatario['rol'] === 'administrador'
            ? 'Te avisamos porque administrás estas unidades.'
            : 'El pago queda guardado en el contrato y se te liquida cuando se registra el ingreso del huésped.';
        $pagina = $destinatario['rol'] === 'administrador' ? '/vistas/homes/index-administrador.html' : '/vistas/homes/index-propietario.html';

        $usuario = $destinatario['usuario'];
        $enlace = Config::obtener('app.url_front') . $pagina;
        $e = fn (string $texto) => htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
        $lista = implode('', array_map(fn ($linea) => '<li>' . $e($linea) . '</li>', $lineas));
        $html = '<p>¡Hola, ' . $e($usuario['nombre']) . '!</p><p>' . $e($intro) . "</p><ul>$lista</ul><p>" . $e($cierre) . '</p>'
            . "<p><a href=\"{$enlace}\" style=\"display:inline-block;padding:12px 20px;border-radius:6px;background-color:#1f6f54;color:#ffffff;font-weight:bold;text-decoration:none\">Ver mis reservas</a></p>";
        $textoPlano = "¡Hola, {$usuario['nombre']}!\n\n$intro\n\n- " . implode("\n- ", $lineas) . "\n\n$cierre\n\nVer mis reservas: $enlace";

        EnviadorMail::enviar($usuario['mail'], $usuario['nombre'], $asunto, $html, $textoPlano);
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
