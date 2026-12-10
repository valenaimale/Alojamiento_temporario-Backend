<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Config\Config;
use App\Database\Conexion;
use App\Log\Log;
use App\Request\Respuesta;
use PDO;

//La pantalla "Estado del sistema" del backoffice (observabilidad): de un vistazo, si la API y la base responden,
//si las tareas programadas (los crons) corren a horario y sin errores, y qué cosas del negocio están esperando
//(devoluciones sin salir, liquidaciones sin pagar, calendarios externos con error).
//Es solo de lectura y no muestra datos personales ni secretos.
class EstadoSistemaController
{
    //Cada cuánto corre cada grupo (docs/despliegue.md) y a partir de cuántos minutos sin correr se avisa
    public const GRUPOS = [
        'frecuentes' => ['cada' => 'cada 10 minutos', 'atrasado_despues_de_minutos' => 25],
        'diarias'    => ['cada' => 'todos los días a las 6', 'atrasado_despues_de_minutos' => 26 * 60],
    ];

    //GET /backoffice/estado-sistema
    public function estado()
    {
        Autorizacion::requiere('backoffice');

        $pdo = Conexion::obtener();
        $inicio = hrtime(true);
        $pdo->query('SELECT 1')->fetchColumn();
        $latencia = round((hrtime(true) - $inicio) / 1_000_000, 1);

        Respuesta::json([
            'generado_en' => gmdate('Y-m-d\TH:i:s\Z'),
            'api' => [
                'version'  => EstadoController::version(),
                'replica'  => gethostname(),
                'sesiones' => getenv('SESIONES_DRIVER') ?: Config::obtener('sesiones.driver'),
                'php'      => PHP_VERSION,
            ],
            'base_de_datos' => ['estado' => 'ok', 'latencia_ms' => $latencia],
            'tareas'        => $this->tareas($pdo),
            'negocio'       => $this->negocio($pdo),
        ]);
    }

    //Por grupo: la última corrida (con cada tarea), si está atrasado, y las fallas de las últimas 24 horas
    private function tareas(PDO $pdo): array
    {
        $grupos = [];
        foreach (self::GRUPOS as $grupo => $config) {
            $ultima = $pdo->prepare('SELECT corrida FROM corridas_de_tareas WHERE grupo = ? ORDER BY id DESC LIMIT 1');
            $ultima->execute([$grupo]);
            $corrida = $ultima->fetchColumn();

            $tareas = [];
            if ($corrida !== false) {
                $consulta = $pdo->prepare(
                    'SELECT tarea, empezo_en, termino_en, duracion_ms, codigo FROM corridas_de_tareas WHERE corrida = ? ORDER BY id'
                );
                $consulta->execute([$corrida]);
                $tareas = array_map(fn ($t) => [
                    'tarea'       => $t['tarea'],
                    'empezo_en'   => $this->iso($t['empezo_en']),
                    'termino_en'  => $this->iso($t['termino_en']),
                    'duracion_ms' => $t['duracion_ms'] === null ? null : (int) $t['duracion_ms'],
                    'codigo'      => $t['codigo'] === null ? null : (int) $t['codigo'],
                    'resultado'   => $t['codigo'] === null ? 'corriendo' : ((int) $t['codigo'] === 0 ? 'ok' : 'error'),
                ], $consulta->fetchAll(PDO::FETCH_ASSOC));
            }

            $minutos = null;
            if ($tareas) {
                $minutos = intdiv(time() - strtotime($tareas[0]['empezo_en']), 60);
            }

            //las fallas de las últimas 24 horas, con el final de lo que imprimió cada una (para ver el error)
            $fallas = $pdo->prepare(
                'SELECT tarea, empezo_en, codigo, salida FROM corridas_de_tareas
                 WHERE grupo = ? AND codigo <> 0 AND empezo_en >= UTC_TIMESTAMP() - INTERVAL 1 DAY
                 ORDER BY id DESC LIMIT 20'
            );
            $fallas->execute([$grupo]);

            $grupos[] = [
                'grupo'          => $grupo,
                'cada'           => $config['cada'],
                'ultima_corrida' => $tareas ? $tareas[0]['empezo_en'] : null,
                'hace_minutos'   => $minutos,
                'atrasado'       => $minutos === null || $minutos > $config['atrasado_despues_de_minutos'],
                'tareas'         => $tareas,
                'fallas_24h'     => array_map(fn ($f) => [
                    'tarea'     => $f['tarea'],
                    'empezo_en' => $this->iso($f['empezo_en']),
                    'codigo'    => (int) $f['codigo'],
                    'salida'    => (string) $f['salida'],
                ], $fallas->fetchAll(PDO::FETCH_ASSOC)),
            ];
        }
        return $grupos;
    }

    //Contadores del negocio que conviene mirar: lo que está esperando a una tarea o a una persona.
    //Si una consulta falla (por ejemplo, falta una tabla), ese contador queda en null y se anota en los logs.
    private function negocio(PDO $pdo): array
    {
        $consultas = [
            'reservas_esperando_sena'    => "SELECT COUNT(*) FROM reservas WHERE estado = 'pendiente'",
            'devoluciones_pendientes'    => "SELECT COUNT(*) FROM pagos WHERE tipo = 'devolucion' AND estado = 'pendiente'",
            'liquidaciones_sin_pagar'    => "SELECT COUNT(*) FROM liquidaciones WHERE estado = 'pendiente'",
            'calendarios_con_error'      => 'SELECT COUNT(*) FROM calendarios_externos WHERE ultimo_error_en IS NOT NULL
                                             AND (ultima_sincronizacion IS NULL OR ultimo_error_en >= ultima_sincronizacion)',
            'eventos_24h'                => 'SELECT COUNT(*) FROM eventos WHERE creado_en >= UTC_TIMESTAMP() - INTERVAL 1 DAY',
            'inicios_sesion_fallidos_24h' => "SELECT COUNT(*) FROM eventos WHERE tipo = 'cuenta.inicio_sesion_fallido'
                                             AND creado_en >= UTC_TIMESTAMP() - INTERVAL 1 DAY",
        ];
        $resultado = [];
        foreach ($consultas as $nombre => $sql) {
            try {
                $resultado[$nombre] = (int) $pdo->query($sql)->fetchColumn();
            } catch (\Throwable $e) {
                Log::warning("Estado del sistema: no se pudo contar $nombre", $e);
                $resultado[$nombre] = null;
            }
        }
        return $resultado;
    }

    //Una fecha UTC de la base en formato ISO (para que el front la muestre en la hora de Argentina)
    private function iso(?string $fecha): ?string
    {
        return $fecha === null ? null : str_replace(' ', 'T', $fecha) . 'Z';
    }
}
