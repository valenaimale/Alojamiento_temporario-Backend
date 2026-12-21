<?php

namespace App\Validacion;

//Pide el backup de la base a GitHub Actions cuando hace falta. El horario de GitHub ("cada hora") no es confiable:
//GitHub demora o saltea las ejecuciones programadas (medido el 19/12/2026: la mitad de los backups salió más de 15
//horas después del anterior). El cron de las tareas frecuentes de Railway, que sí corre puntual cada 10 minutos, se
//fija cuándo fue el último backup y, si pasó más de una hora, lo pide con el botón "Run workflow" por la API.
//El backup en sí (el dump cifrado, la prueba de restauración y el guardado por 30 días) sigue en GitHub
//(.github/workflows/backup-bd.yml, docs/backups.md). El horario de GitHub queda como respaldo si Railway falla.
//
//Necesita la variable GITHUB_TOKEN_BACKUP: un token de GitHub con permiso "Actions: read and write" solo sobre el
//repo del back. Sin ella no hace nada (los backups los sigue programando GitHub). GITHUB_REPO es opcional.
class PedidoDeBackup
{
    //Cada cuánto tiene que haber un backup, en minutos (RPO de 1 hora). Un poco menos de 60: el cron corre cada 10
    //minutos, y con 60 justos el backup podría salir recién a los 69
    public const MINUTOS = 55;

    //El workflow que hace el backup y el repo, si no se configura otro
    private const WORKFLOW = 'backup-bd.yml';
    private const REPO = 'valenaimale/Alojamiento_temporario-Backend';

    //Pide el backup si hace falta. Devuelve qué hizo, para mostrarlo en la salida del cron.
    //Lanza una excepción si GitHub responde con un error (así el cron se marca como fallido y se ve en Railway).
    public static function pedirSiHaceFalta(): string
    {
        $token = getenv('GITHUB_TOKEN_BACKUP') ?: '';
        if ($token === '') {
            return 'Sin GITHUB_TOKEN_BACKUP: no pido backups (los programa GitHub).';
        }
        $repo = getenv('GITHUB_REPO') ?: self::REPO;
        $base = "https://api.github.com/repos/$repo/actions/workflows/" . self::WORKFLOW;

        [$codigo, $cuerpo] = self::pedir('GET', "$base/runs?per_page=5", $token);
        if ($codigo !== 200) {
            throw new \RuntimeException("GitHub respondió $codigo al pedir las ejecuciones del backup");
        }
        $corridas = json_decode($cuerpo, true)['workflow_runs'] ?? [];

        $motivo = self::motivoParaEsperar($corridas, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if ($motivo !== null) {
            return "No pido backup: $motivo.";
        }

        [$codigo] = self::pedir('POST', "$base/dispatches", $token, ['ref' => 'main']);
        if ($codigo !== 204) {
            throw new \RuntimeException("GitHub respondió $codigo al pedir el backup");
        }
        return 'Pedí un backup a GitHub Actions.';
    }

    //Por qué no hace falta pedir un backup todavía, o null si hay que pedirlo. $corridas: las últimas ejecuciones del
    //workflow como las devuelve la API de GitHub (la más nueva primero). Cuenta cualquier ejecución, haya salido bien o
    //mal: si falló, se vuelve a pedir recién en una hora (si la base está caída, reintentar cada 10 minutos no ayuda).
    public static function motivoParaEsperar(array $corridas, \DateTimeImmutable $ahora): ?string
    {
        foreach ($corridas as $corrida) {
            if (in_array($corrida['status'] ?? '', ['queued', 'in_progress', 'waiting', 'pending', 'requested'], true)) {
                return 'hay un backup en curso';
            }
        }
        if ($corridas === []) {
            return null;
        }
        $ultima = new \DateTimeImmutable($corridas[0]['created_at']);
        $minutos = intdiv($ahora->getTimestamp() - $ultima->getTimestamp(), 60);
        return $minutos < self::MINUTOS ? "el último es de hace $minutos minutos" : null;
    }

    //Un pedido a la API de GitHub con el token. Devuelve [código HTTP, cuerpo].
    private static function pedir(string $metodo, string $url, string $token, ?array $datos = null): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/vnd.github+json',
                "Authorization: Bearer $token",
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: HayLugar-tareas-programadas',
                'Content-Type: application/json',
            ],
        ]);
        if ($datos !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($datos));
        }
        $cuerpo = curl_exec($curl);
        if ($cuerpo === false) {
            throw new \RuntimeException('No se pudo conectar con GitHub: ' . curl_error($curl));
        }
        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $cuerpo];
    }
}
