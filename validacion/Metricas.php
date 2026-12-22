<?php

namespace App\Validacion;

use App\Database\Conexion;
use App\Log\Log;

//Arma el texto de GET /metricas en el formato de Prometheus (una línea por serie: nombre{etiquetas} valor).
//Lo lee Grafana Cloud cada minuto. Son solo números: ningún dato personal.
//  - Pedidos HTTP (tráfico, errores, latencia): los contadores que anota MedicionHttp.
//  - Base de datos (saturación): si responde, cuánto ocupa contra la capacidad del plan, conexiones usadas.
//  - Réplica: memoria usada contra el límite del contenedor (si se puede leer).
//  - Negocio: reservas, pagos fallidos, liquidaciones y devoluciones pendientes, crons y backup.
//Si la base no responde, igual devuelve lo que puede, con haylugar_base_de_datos_arriba en 0: justo ahí más
//hace falta que Grafana se entere.
class Metricas
{
    //Cada cuánto se le pregunta a GitHub por el último backup, en segundos (GitHub limita las consultas)
    private const CACHE_BACKUP = 600;

    //Lo que ya se escribió, línea por línea
    private array $lineas = [];

    //El texto completo de /metricas
    public static function texto(): string
    {
        $m = new self();
        $m->http();
        $m->replica();
        $m->baseYNegocio();
        $m->backup();
        return implode("\n", $m->lineas) . "\n";
    }

    //Los pedidos HTTP: un contador por ruta y código, y el histograma de duración por ruta
    private function http(): void
    {
        try {
            $contadores = AlmacenMetricas::todos();
        } catch (\Throwable $e) {
            Log::warning('No se pudieron leer los contadores de las métricas', $e);
            return;
        }
        ksort($contadores);
        $this->tipo('haylugar_http_pedidos_total', 'counter', 'Pedidos HTTP atendidos, por ruta y código');
        foreach ($contadores as $campo => $valor) {
            $partes = explode("\t", $campo);
            if ($partes[0] === 'pedidos') {
                $this->serie('haylugar_http_pedidos_total', ['ruta' => $partes[1], 'codigo' => $partes[2]], $valor);
            }
        }
        $this->tipo('haylugar_http_duracion_segundos', 'histogram', 'Cuánto tardaron los pedidos HTTP, por ruta');
        foreach ($contadores as $campo => $valor) {
            $partes = explode("\t", $campo);
            if ($partes[0] !== 'duracion_cantidad') {
                continue;
            }
            $ruta = $partes[1];
            foreach (MedicionHttp::LIMITES as $limite) {
                $this->serie('haylugar_http_duracion_segundos_bucket', ['ruta' => $ruta, 'le' => $limite], $contadores["duracion_balde\t$ruta\t$limite"] ?? 0);
            }
            $this->serie('haylugar_http_duracion_segundos_bucket', ['ruta' => $ruta, 'le' => '+Inf'], $valor);
            $this->serie('haylugar_http_duracion_segundos_sum', ['ruta' => $ruta], $contadores["duracion_suma\t$ruta"] ?? 0);
            $this->serie('haylugar_http_duracion_segundos_count', ['ruta' => $ruta], $valor);
        }
    }

    //La memoria del contenedor de esta réplica (cgroup v2 de Linux). En Windows o fuera de un contenedor no está: se omite
    private function replica(): void
    {
        $usada = @file_get_contents('/sys/fs/cgroup/memory.current');
        $limite = @file_get_contents('/sys/fs/cgroup/memory.max');
        if ($usada === false || $limite === false || trim($limite) === 'max') {
            return;
        }
        $replica = ['replica' => (string) gethostname()];
        $this->tipo('haylugar_replica_memoria_bytes', 'gauge', 'Memoria usada por el contenedor de la réplica');
        $this->serie('haylugar_replica_memoria_bytes', $replica, (float) trim($usada));
        $this->tipo('haylugar_replica_memoria_limite_bytes', 'gauge', 'Memoria máxima del contenedor de la réplica');
        $this->serie('haylugar_replica_memoria_limite_bytes', $replica, (float) trim($limite));
    }

    //La base (si responde, cuánto ocupa, conexiones) y, si responde, las métricas de negocio
    private function baseYNegocio(): void
    {
        $this->tipo('haylugar_base_de_datos_arriba', 'gauge', '1 si la base de datos responde, 0 si no');
        try {
            $pdo = Conexion::obtener();
            $pdo->query('SELECT 1')->fetchColumn();
        } catch (\Throwable $e) {
            Log::error('Métricas: la base de datos no responde', $e);
            $this->serie('haylugar_base_de_datos_arriba', [], 0);
            return;
        }
        $this->serie('haylugar_base_de_datos_arriba', [], 1);

        try {
            $this->saturacionDeLaBase($pdo);
        } catch (\Throwable $e) {
            Log::error('Métricas: no se pudieron calcular las de la base', $e);
        }
        try {
            $this->negocio($pdo);
        } catch (\Throwable $e) {
            Log::error('Métricas: no se pudieron calcular las de negocio', $e);
        }
    }

    //Cuánto disco y cuántas conexiones usa la base, contra lo que tiene disponible
    private function saturacionDeLaBase(\PDO $pdo): void
    {
        //Espacio: lo que ocupan las tablas y los binlogs (el registro de cambios de MySQL, que también ocupa disco)
        $datos = (float) $pdo->query(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()'
        )->fetchColumn();
        $binlogs = 0.0;
        try {
            foreach ($pdo->query('SHOW BINARY LOGS')->fetchAll() as $binlog) {
                $binlogs += (float) $binlog['File_size'];
            }
        } catch (\Throwable $e) {
            //sin permiso para verlos: se cuentan solo las tablas
        }
        $this->tipo('haylugar_base_de_datos_bytes', 'gauge', 'Espacio que ocupa la base: tablas y binlogs');
        $this->serie('haylugar_base_de_datos_bytes', ['parte' => 'tablas'], $datos);
        $this->serie('haylugar_base_de_datos_bytes', ['parte' => 'binlogs'], $binlogs);
        $capacidad = (float) (getenv('DB_CAPACIDAD_GB') ?: 0) * 1024 ** 3;
        if ($capacidad > 0) {
            $this->tipo('haylugar_base_de_datos_capacidad_bytes', 'gauge', 'Disco del plan de la base (DB_CAPACIDAD_GB)');
            $this->serie('haylugar_base_de_datos_capacidad_bytes', [], $capacidad);
        }

        //Conexiones: las que están abiertas contra el máximo que acepta el servidor
        $abiertas = $pdo->query("SHOW GLOBAL STATUS LIKE 'Threads_connected'")->fetch();
        $this->tipo('haylugar_base_de_datos_conexiones', 'gauge', 'Conexiones abiertas a MySQL');
        $this->serie('haylugar_base_de_datos_conexiones', [], (float) ($abiertas['Value'] ?? 0));
        $this->tipo('haylugar_base_de_datos_conexiones_maximas', 'gauge', 'Máximo de conexiones que acepta MySQL');
        $this->serie('haylugar_base_de_datos_conexiones_maximas', [], (float) $pdo->query('SELECT @@max_connections')->fetchColumn());
    }

    //Las métricas de negocio: las calcula la base en el momento (son pocas consultas y Grafana pregunta una vez por minuto)
    private function negocio(\PDO $pdo): void
    {
        $this->tipo('haylugar_reservas', 'gauge', 'Reservas por estado (sin extensiones ni pagos de cambios de fecha)');
        $estados = $pdo->query(
            'SELECT estado, COUNT(*) AS cantidad FROM reservas
             WHERE extiende_reserva_id IS NULL AND cambio_de_reserva_id IS NULL GROUP BY estado'
        )->fetchAll();
        foreach ($estados as $fila) {
            $this->serie('haylugar_reservas', ['estado' => $fila['estado']], (float) $fila['cantidad']);
        }

        $this->numero($pdo, 'haylugar_reservas_creadas_24h', 'Reservas creadas en las últimas 24 horas',
            'SELECT COUNT(*) FROM reservas WHERE creado_en >= UTC_TIMESTAMP() - INTERVAL 1 DAY
               AND extiende_reserva_id IS NULL AND cambio_de_reserva_id IS NULL');
        $this->numero($pdo, 'haylugar_pagos_fallidos_24h', 'Pagos que fallaron en las últimas 24 horas',
            "SELECT COUNT(*) FROM pagos WHERE estado = 'fallido' AND creado_en >= UTC_TIMESTAMP() - INTERVAL 1 DAY");
        $this->numero($pdo, 'haylugar_liquidaciones_pendientes', 'Liquidaciones pendientes de pago',
            "SELECT COUNT(*) FROM liquidaciones WHERE estado = 'pendiente'");
        $this->numero($pdo, 'haylugar_devoluciones_pendientes', 'Devoluciones al huésped que todavía no se confirmaron',
            "SELECT COUNT(*) FROM pagos WHERE tipo = 'devolucion' AND estado = 'pendiente'");
        $this->numero($pdo, 'haylugar_devolucion_mas_vieja_segundos', 'Hace cuánto espera la devolución pendiente más vieja (0 si no hay)',
            "SELECT COALESCE(TIMESTAMPDIFF(SECOND, MIN(creado_en), UTC_TIMESTAMP()), 0) FROM pagos
             WHERE tipo = 'devolucion' AND estado = 'pendiente'");

        //Los crons: hace cuánto terminó la última tarea de cada grupo, y cuántas fallaron en la última hora.
        //Las que no terminaron (termino_en vacío: corriendo o cortadas) no cuentan. Primero se piden los datos y
        //después se escribe: en el formato de Prometheus, las series de una métrica van todas juntas
        $grupos = $pdo->query(
            'SELECT grupo, TIMESTAMPDIFF(SECOND, MAX(termino_en), UTC_TIMESTAMP()) AS hace,
                    SUM(codigo <> 0 AND termino_en >= UTC_TIMESTAMP() - INTERVAL 1 HOUR) AS fallidas
             FROM corridas_de_tareas WHERE termino_en IS NOT NULL GROUP BY grupo'
        )->fetchAll();
        $this->tipo('haylugar_cron_segundos_desde_ultima_corrida', 'gauge', 'Hace cuánto terminó la última tarea del grupo');
        foreach ($grupos as $fila) {
            $this->serie('haylugar_cron_segundos_desde_ultima_corrida', ['grupo' => $fila['grupo']], (float) $fila['hace']);
        }
        $this->tipo('haylugar_cron_tareas_fallidas_1h', 'gauge', 'Tareas del grupo que fallaron en la última hora');
        foreach ($grupos as $fila) {
            $this->serie('haylugar_cron_tareas_fallidas_1h', ['grupo' => $fila['grupo']], (float) $fila['fallidas']);
        }
    }

    //El último backup que salió bien, según GitHub Actions. Se pregunta como mucho cada 10 minutos por réplica
    //(GitHub limita las consultas); con GITHUB_TOKEN_BACKUP, la consulta va con el token. Si GitHub no responde, se
    //sigue con el último dato y no se reintenta hasta dentro de 10 minutos: así /metricas no queda lenta en cada lectura
    private function backup(): void
    {
        $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'haylugar-ultimo-backup.txt';
        $ultimo = (string) @file_get_contents($cache);
        if (!is_file($cache) || time() - (int) @filemtime($cache) > self::CACHE_BACKUP) {
            $ultimo = $this->ultimoBackupDeGithub() ?? $ultimo;
            @file_put_contents($cache, $ultimo);
        }
        $cuando = $ultimo === '' ? false : strtotime($ultimo);
        if ($cuando === false) {
            return;
        }
        $this->tipo('haylugar_backup_segundos_desde_ultimo_ok', 'gauge', 'Hace cuánto salió bien el último backup');
        $this->serie('haylugar_backup_segundos_desde_ultimo_ok', [], (float) max(0, time() - $cuando));
    }

    //Cuándo terminó el último backup exitoso ("2026-12-21T17:53:10Z"), o null si GitHub no respondió
    private function ultimoBackupDeGithub(): ?string
    {
        $repo = getenv('GITHUB_REPO') ?: 'valenaimale/Alojamiento_temporario-Backend';
        $curl = curl_init("https://api.github.com/repos/$repo/actions/workflows/backup-bd.yml/runs?status=success&per_page=1");
        $encabezados = ['Accept: application/vnd.github+json', 'User-Agent: HayLugar-metricas'];
        if (getenv('GITHUB_TOKEN_BACKUP')) {
            $encabezados[] = 'Authorization: Bearer ' . getenv('GITHUB_TOKEN_BACKUP');
        }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => $encabezados]);
        $cuerpo = curl_exec($curl);
        if ($cuerpo === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }
        return json_decode((string) $cuerpo, true)['workflow_runs'][0]['updated_at'] ?? null;
    }

    //Una métrica de un solo número que sale de una consulta
    private function numero(\PDO $pdo, string $nombre, string $ayuda, string $sql): void
    {
        $this->tipo($nombre, 'gauge', $ayuda);
        $this->serie($nombre, [], (float) $pdo->query($sql)->fetchColumn());
    }

    //Las líneas # HELP y # TYPE de una métrica
    private function tipo(string $nombre, string $tipo, string $ayuda): void
    {
        $this->lineas[] = "# HELP $nombre $ayuda";
        $this->lineas[] = "# TYPE $nombre $tipo";
    }

    //Una serie: nombre{etiqueta="valor",...} número. En los valores de las etiquetas se escapan \ " y saltos de línea
    private function serie(string $nombre, array $etiquetas, float|int $valor): void
    {
        $partes = [];
        foreach ($etiquetas as $clave => $texto) {
            $partes[] = $clave . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $texto) . '"';
        }
        $this->lineas[] = $nombre . ($partes === [] ? '' : '{' . implode(',', $partes) . '}') . ' ' . self::numeroComoTexto($valor);
    }

    //Un número como lo espera Prometheus: entero sin decimales, o con punto decimal
    private static function numeroComoTexto(float|int $valor): string
    {
        return floor((float) $valor) == $valor ? (string) (int) $valor : rtrim(sprintf('%.6F', $valor), '0');
    }
}
