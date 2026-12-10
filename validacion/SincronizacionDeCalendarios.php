<?php

namespace App\Validacion;

use App\Log\Evento;
use App\Database\Conexion;
use App\Log\Log;
use App\Repository\UnidadRepository;

//Sincronizar la agenda con Booking y Airbnb (US3.5, RF-16): baja el calendario iCal de cada unidad y bloquea acá
//las noches que allá están ocupadas, para no vender dos veces la misma noche.
//
//Reglas que importan:
//  - Los bloqueos que crea son SUYOS (bloqueos_calendario.calendario_id): los que cargó una persona a mano no se
//    tocan nunca, ni para moverlos ni para borrarlos.
//  - Una noche que ya tiene una reserva nuestra o cualquier otro bloqueo NO se bloquea: se cuenta como conflicto
//    y se le avisa al propietario. Pisar una reserva propia sería cancelársela al huésped sin que nadie lo decida.
//    Si la ocupa otro evento del MISMO calendario (dos feriados el mismo día), no es un conflicto: ya está bloqueada.
//  - Las noches pasadas no se bloquean ni se liberan, igual que en los bloqueos a mano.
//  - Si el calendario no responde o contesta cualquier cosa, se anota el error y NO se borra nada: los bloqueos
//    que ya estaban siguen, que es lo seguro. Una caída de Booking no tiene por qué liberar noches vendidas.
//
//La bajada se puede reemplazar (parámetro $bajar) para probar sin red.
class SincronizacionDeCalendarios
{
    public const SEGUNDOS_DE_ESPERA = 15;
    public const MAXIMO_BYTES = 2_000_000;//un calendario de reservas pesa unos pocos KB
    public const MOTIVO = 'reserva_externa';
    private const YA_LO_BLOQUEO_ESTE = 'mismo_calendario';

    //Sincroniza los calendarios de una unidad, o todos si $unidadId es null (el cron).
    //Devuelve una fila por calendario: ['id', 'nombre', 'unidad_id', 'bloqueadas', 'liberadas', 'conflictos', 'error',
    //'error_del_enlace']. error_del_enlace es true si el problema es el enlace (no responde, no es un iCal): lo
    //arregla el propietario, no es una falla nuestra.
    public static function sincronizar(?int $unidadId = null, ?callable $bajar = null): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT c.* FROM calendarios_externos c' . ($unidadId === null ? '' : ' WHERE c.unidad_id = ?') . ' ORDER BY c.id'
        );
        $consulta->execute($unidadId === null ? [] : [$unidadId]);

        $resultados = [];
        foreach ($consulta->fetchAll() as $calendario) {
            $resultados[] = self::uno($calendario, $bajar);
        }
        return $resultados;
    }

    //Sincroniza un calendario: lo baja, lo lee y deja la agenda igual a lo que dice
    public static function uno(array $calendario, ?callable $bajar = null): array
    {
        $resultado = [
            'id'         => (int) $calendario['id'],
            'nombre'     => $calendario['nombre'],
            'unidad_id'  => (int) $calendario['unidad_id'],
            'bloqueadas' => 0,
            'liberadas'  => 0,
            'conflictos' => [],
            'error'      => null,
            'error_del_enlace' => false,
        ];

        try {
            $texto = ($bajar ?? [self::class, 'bajar'])($calendario['url']);
            $eventos = CalendarioICal::eventos($texto);
        } catch (\Throwable $problema) {
            //no se pudo leer: se anota y se deja todo como está. Es un aviso y no un error: el enlace lo cargó el
            //propietario, que ve el problema en la pantalla de su unidad
            self::anotarError((int) $calendario['id'], $problema->getMessage());
            Log::warning('No se pudo sincronizar el calendario ' . $calendario['id'] . ': ' . $problema->getMessage());
            return ['error' => $problema->getMessage(), 'error_del_enlace' => true] + $resultado;
        }

        $aplicado = self::aplicar($calendario, $eventos);
        if ($aplicado['bloqueadas'] > 0 || $aplicado['liberadas'] > 0 || $aplicado['conflictos'] !== []) {
            Evento::registrar('calendario.sincronizado', ['unidad_id' => (int) $calendario['unidad_id']], [
                'calendario' => $calendario['nombre'], 'bloqueadas' => $aplicado['bloqueadas'],
                'liberadas' => $aplicado['liberadas'], 'conflictos' => count($aplicado['conflictos']),
            ]);
        }
        return $aplicado + $resultado;
    }

    //Baja el calendario. Lanza una excepción con un mensaje que el propietario pueda entender.
    //
    //La dirección la escribió un usuario, así que antes de salir se controla a dónde lleva (DireccionExterna):
    //no se sale a la red interna, y las redirecciones NO las sigue curl sola, porque un servidor público puede
    //contestar una redirección hacia adentro. Cada salto vuelve a pasar por el mismo control.
    public static function bajar(string $url): string
    {
        $saltos = 0;
        while (true) {
            $destino = DireccionExterna::resolver($url);//lanza si no se puede salir ahí
            [$cuerpo, $codigo, $ubicacion, $error] = self::pedir($destino);

            if ($cuerpo === false) {
                throw new \RuntimeException("No pudimos leer el calendario: $error");
            }
            if ($codigo >= 300 && $codigo < 400 && $ubicacion !== null) {
                if (++$saltos > DireccionExterna::MAXIMOS_SALTOS) {
                    throw new \RuntimeException('El calendario redirige demasiadas veces');
                }
                $url = DireccionExterna::absoluta($url, $ubicacion);
                continue;//el control de la dirección se vuelve a hacer con la nueva
            }
            if ($codigo >= 400) {
                throw new \RuntimeException("El calendario respondió $codigo: revisá que el enlace siga siendo válido");
            }
            if (stripos($cuerpo, 'BEGIN:VCALENDAR') === false) {
                throw new \RuntimeException('Esa dirección no devuelve un calendario iCal');
            }
            return $cuerpo;
        }
    }

    //Una sola petición, sin seguir redirecciones y conectándose a la IP que ya se controló (CURLOPT_RESOLVE):
    //así el dominio no puede cambiar de IP entre el control y la conexión.
    //Devuelve [cuerpo|false, código, Location|null, error de curl].
    private static function pedir(array $destino): array
    {
        $curl = curl_init($destino['url']);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,//las redirecciones se siguen a mano, controlando cada una
            CURLOPT_PROTOCOLS_STR  => 'http,https',
            CURLOPT_RESOLVE        => ["{$destino['host']}:{$destino['puerto']}:{$destino['ip']}"],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::SEGUNDOS_DE_ESPERA,
            CURLOPT_USERAGENT      => 'HayLugar/1.0 (sincronizacion de calendarios)',
            //no se descarga un archivo enorme: un calendario de reservas pesa unos pocos KB
            CURLOPT_BUFFERSIZE     => 16384,
            CURLOPT_NOPROGRESS     => false,
            CURLOPT_PROGRESSFUNCTION => fn ($recurso, $total, $bajado) => $bajado > self::MAXIMO_BYTES ? 1 : 0,
        ]);
        $respuesta = curl_exec($curl);
        $codigo = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $ubicacion = curl_getinfo($curl, CURLINFO_REDIRECT_URL) ?: null;
        $error = curl_error($curl);

        return [$respuesta === false ? false : (string) $respuesta, $codigo, $ubicacion, $error];
    }

    //Deja los bloqueos de este calendario iguales a sus eventos, sin tocar nada que no sea suyo
    private static function aplicar(array $calendario, array $eventos): array
    {
        $pdo = Conexion::obtener();
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        $calendarioId = (int) $calendario['id'];
        $unidadId = (int) $calendario['unidad_id'];

        //las noches pasadas no se tocan: ni se bloquean ni se liberan
        $eventos = array_values(array_filter($eventos, fn (array $evento) => $evento['hasta'] >= $hoy));

        $pdo->beginTransaction();
        try {
            UnidadRepository::lockPorId($unidadId);//dos bloqueos a la vez no pueden pisarse

            $consulta = $pdo->prepare(
                'SELECT id, uid_externo, fecha_desde, fecha_hasta FROM bloqueos_calendario
                 WHERE calendario_id = ? AND fecha_hasta >= ?'
            );
            $consulta->execute([$calendarioId, $hoy]);
            $cambios = CalendarioICal::cambios($consulta->fetchAll(), $eventos);

            $liberadas = 0;
            if ($cambios['bajas'] !== []) {
                $marcas = implode(',', array_fill(0, count($cambios['bajas']), '?'));
                $borrar = $pdo->prepare("DELETE FROM bloqueos_calendario WHERE calendario_id = ? AND id IN ($marcas)");
                $borrar->execute([$calendarioId, ...$cambios['bajas']]);
                $liberadas = $borrar->rowCount();
            }

            $insertar = $pdo->prepare(
                'INSERT INTO bloqueos_calendario (unidad_id, fecha_desde, fecha_hasta, motivo, detalle, creado_por,
                                                  calendario_id, uid_externo)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $bloqueadas = 0;
            $conflictos = [];
            foreach ($cambios['altas'] as $evento) {
                $choque = self::ocupado($unidadId, $calendarioId, $evento['desde'], $evento['hasta']);
                if ($choque === self::YA_LO_BLOQUEO_ESTE) {
                    continue;//otro evento del mismo calendario ya ocupa esas noches (dos feriados el mismo día)
                }
                if ($choque !== null) {
                    $conflictos[] = ['desde' => $evento['desde'], 'hasta' => $evento['hasta'], 'motivo' => $choque];
                    continue;
                }
                $insertar->execute([
                    $unidadId, $evento['desde'], $evento['hasta'], self::MOTIVO,
                    mb_substr(trim($calendario['nombre'] . ': ' . $evento['resumen'], ': '), 0, 255),
                    $calendario['creado_por'], $calendarioId, $evento['uid'],
                ]);
                $bloqueadas++;
            }

            $pdo->prepare(
                'UPDATE calendarios_externos
                 SET ultima_sincronizacion = UTC_TIMESTAMP(), ultimo_error = NULL, ultimo_error_en = NULL,
                     noches_bloqueadas = (SELECT COUNT(*) FROM bloqueos_calendario WHERE calendario_id = ?)
                 WHERE id = ?'
            )->execute([$calendarioId, $calendarioId]);

            $pdo->commit();
            return ['bloqueadas' => $bloqueadas, 'liberadas' => $liberadas, 'conflictos' => $conflictos, 'error' => null];
        } catch (\Throwable $problema) {
            $pdo->rollBack();
            self::anotarError($calendarioId, 'No pudimos guardar los bloqueos: ' . $problema->getMessage());
            Log::error("No se pudieron guardar los bloqueos del calendario $calendarioId: " . $problema->getMessage());
            return ['bloqueadas' => 0, 'liberadas' => 0, 'conflictos' => [], 'error' => 'No pudimos guardar los bloqueos'];
        }
    }

    //Por qué no se pueden bloquear esas noches ('reserva' o 'bloqueo'), YA_LO_BLOQUEO_ESTE si las ocupa otro evento
    //de este mismo calendario (no es un conflicto: la noche ya está bloqueada por él), o null si están libres
    private static function ocupado(int $unidadId, int $calendarioId, string $desde, string $hasta): ?string
    {
        $pdo = Conexion::obtener();

        //un bloqueo a mano o de otro calendario sí es un conflicto
        $consulta = $pdo->prepare(
            'SELECT 1 FROM bloqueos_calendario
             WHERE unidad_id = ? AND fecha_desde <= ? AND fecha_hasta >= ? AND NOT (calendario_id <=> ?)
             LIMIT 1'
        );
        $consulta->execute([$unidadId, $hasta, $desde, $calendarioId]);
        if ($consulta->fetchColumn() !== false) {
            return 'bloqueo';
        }

        //la noche del egreso no es de la reserva: por eso fecha_egreso > $desde
        $consulta = $pdo->prepare(
            'SELECT 1 FROM reservas
             WHERE unidad_id = ? AND ' . VencimientoReserva::ocupaNoches() . ' AND fecha_ingreso <= ? AND fecha_egreso > ?
             LIMIT 1'
        );
        $consulta->execute([$unidadId, $hasta, $desde]);
        if ($consulta->fetchColumn() !== false) {
            return 'reserva';
        }

        $consulta = $pdo->prepare(
            'SELECT 1 FROM bloqueos_calendario WHERE calendario_id = ? AND fecha_desde <= ? AND fecha_hasta >= ? LIMIT 1'
        );
        $consulta->execute([$calendarioId, $hasta, $desde]);
        return $consulta->fetchColumn() !== false ? self::YA_LO_BLOQUEO_ESTE : null;
    }

    //Deja anotado el error en el calendario, sin tocar la última sincronización que sí anduvo
    private static function anotarError(int $calendarioId, string $mensaje): void
    {
        Conexion::obtener()
            ->prepare('UPDATE calendarios_externos SET ultimo_error = ?, ultimo_error_en = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([mb_substr($mensaje, 0, 255), $calendarioId]);
    }
}
