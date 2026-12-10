<?php

namespace App\Validacion;

use App\Database\Conexion;
use App\Log\Log;

//Corre un grupo de tareas programadas (scripts/tareas-programadas.php) y anota cada corrida en corridas_de_tareas:
//cuándo empezó y terminó, cuánto tardó, el código de salida y el final de lo que imprimió. Es lo que muestra el
//backoffice en "Estado del sistema" para saber si los crons corren, si fallan y por qué, sin entrar a Railway.
//
//Cada tarea corre en su propio proceso, en orden: si una falla, las otras corren igual. Lo que imprime sigue saliendo
//por la consola (los logs de Railway) y los logs técnicos (stderr) pasan derecho. Si la base no responde, las tareas
//corren igual: solo no queda anotado (y queda un aviso en los logs).
class CorridaDeTareas
{
    //Cuánto de lo que imprime cada tarea se guarda (el final, que es donde está el resultado o el error)
    private const LARGO_SALIDA = 4000;
    //Cuántos días se guardan las corridas (las borra la tarea diaria)
    public const DIAS_QUE_SE_GUARDAN = 30;

    //Corre las $tareas ([[script, argumentos], ...]) de la carpeta $carpeta. Devuelve las que fallaron ("script (código N)").
    public static function correr(string $grupo, array $tareas, string $carpeta): array
    {
        $corrida = bin2hex(random_bytes(8));
        $fallaron = [];
        foreach ($tareas as [$script, $argumentos]) {
            echo '[' . gmdate('Y-m-d H:i:s') . " UTC] $script\n";
            $id = self::anotarInicio($corrida, $grupo, $script);
            $inicio = hrtime(true);
            [$codigo, $salida] = self::ejecutar([PHP_BINARY, "$carpeta/$script", ...$argumentos]);
            $milisegundos = intdiv(hrtime(true) - $inicio, 1_000_000);
            self::anotarFin($id, $codigo, $milisegundos, $salida);
            if ($codigo !== 0) {
                $fallaron[] = "$script (código $codigo)";
            }
        }
        return $fallaron;
    }

    //Corre el comando: muestra lo que imprime a medida que sale y lo devuelve. Devuelve [código de salida, salida].
    private static function ejecutar(array $comando): array
    {
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => STDERR], $tuberias);
        if (!is_resource($proceso)) {
            return [127, 'No se pudo arrancar el proceso'];
        }
        $salida = '';
        while (($linea = fgets($tuberias[1])) !== false) {
            echo $linea;//a los logs de Railway, como antes
            $salida .= $linea;
            if (strlen($salida) > self::LARGO_SALIDA * 2) {//no se acumula de más: solo interesa el final
                $salida = substr($salida, -self::LARGO_SALIDA);
            }
        }
        fclose($tuberias[1]);
        return [proc_close($proceso), $salida];
    }

    //Anota que empezó la tarea y devuelve el id de la fila, o null si la base no responde
    private static function anotarInicio(string $corrida, string $grupo, string $tarea): ?int
    {
        try {
            $pdo = Conexion::obtener();
            $pdo->prepare('INSERT INTO corridas_de_tareas (corrida, grupo, tarea, empezo_en) VALUES (?, ?, ?, ?)')
                ->execute([$corrida, $grupo, $tarea, gmdate('Y-m-d H:i:s')]);
            return (int) $pdo->lastInsertId();
        } catch (\Throwable $e) {
            Log::warning("No se pudo anotar el inicio de $tarea", $e);
            return null;
        }
    }

    //Anota cómo terminó la tarea
    private static function anotarFin(?int $id, int $codigo, int $milisegundos, string $salida): void
    {
        if ($id === null) {
            return;
        }
        try {
            $final = mb_strcut($salida, max(0, strlen($salida) - self::LARGO_SALIDA), null, 'UTF-8');//sin cortar una letra a la mitad
            Conexion::obtener()->prepare(
                'UPDATE corridas_de_tareas SET termino_en = ?, duracion_ms = ?, codigo = ?, salida = ? WHERE id = ?'
            )->execute([gmdate('Y-m-d H:i:s'), $milisegundos, $codigo, $final, $id]);
        } catch (\Throwable $e) {
            Log::warning("No se pudo anotar el fin de la corrida $id", $e);
        }
    }

    //Borra las corridas de más de DIAS_QUE_SE_GUARDAN días (la tarea diaria) y devuelve cuántas borró
    public static function borrarViejas(): int
    {
        $consulta = Conexion::obtener()->prepare('DELETE FROM corridas_de_tareas WHERE empezo_en < UTC_TIMESTAMP() - INTERVAL ? DAY');
        $consulta->execute([self::DIAS_QUE_SE_GUARDAN]);
        return $consulta->rowCount();
    }
}
