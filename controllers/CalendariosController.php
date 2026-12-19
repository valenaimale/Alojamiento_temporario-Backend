<?php

namespace App\Controllers;

use App\Autorizacion\PermisosUnidad;
use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Services\ExportacionDeCalendarioService;
use App\Validacion\SincronizacionDeCalendarios;

//Los calendarios de Booking y Airbnb de una unidad (US3.5, RF-16): el propietario pega el enlace iCal que le da
//cada plataforma y las tareas frecuentes bloquean acá las noches que allá están ocupadas.
//Los manejan el propietario y el administrador asignado, igual que los bloqueos a mano (US3.3).
//
//También la vuelta: el enlace iCal propio de la unidad, que se pega en esas plataformas para que bloqueen allá las
//noches vendidas acá (App\Services\ExportacionDeCalendarioService).
//
//La sincronización en sí está en App\Validacion\SincronizacionDeCalendarios; acá están los permisos, la
//validación del enlace y la forma de la respuesta.
class CalendariosController
{
    private const MAXIMO_POR_UNIDAD = 5;
    private const LARGO_NOMBRE = 60;
    private const LARGO_URL = 500;

    //GET /unidades/calendarios?id=5: los calendarios de la unidad, con cómo salió la última sincronización, y la ruta
    //del enlace propio para pegar en las otras plataformas (null si todavía no se creó)
    public function listar()
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::parametroGet('id'));//si no puede, corta acá

        $consulta = Conexion::obtener()->prepare(
            'SELECT id, nombre, url, ultima_sincronizacion, ultimo_error, ultimo_error_en, noches_bloqueadas
             FROM calendarios_externos WHERE unidad_id = ? ORDER BY id'
        );
        $consulta->execute([$unidad['id']]);

        Respuesta::json([
            'calendarios'   => array_map([$this, 'datosDe'], $consulta->fetchAll()),
            'enlace_propio' => (new ExportacionDeCalendarioService())->ruta((int) $unidad['id']),
        ]);
    }

    //POST /unidades/calendarios/enlace: {"unidad_id"}. Crea el enlace iCal de la unidad, o lo cambia si ya tenía uno
    //(por si se filtró): el anterior deja de andar y hay que volver a pegar el nuevo en las otras plataformas.
    public function crearEnlace()
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::datosJson()['unidad_id'] ?? '');

        Respuesta::json([
            'ok'            => 'Listo: copiá el enlace y pegalo en Booking o Airbnb',
            'enlace_propio' => (new ExportacionDeCalendarioService())->crear((int) $unidad['id']),
        ], 201);
    }

    //GET /calendario.ics?token=…: la agenda de la unidad en iCal. Es pública: la leen Booking y Airbnb, que no
    //inician sesión. Solo dice qué noches están ocupadas, y sin el token correcto responde 404.
    public function publicar()
    {
        $ical = (new ExportacionDeCalendarioService())->calendario((string) Request::parametroGet('token'));
        if ($ical === null) {
            return Respuesta::error('No encontramos ese calendario', 404);
        }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="haylugar.ics"');
        header('Cache-Control: no-store');//siempre la agenda de ahora, sin copias viejas en el camino
        echo $ical;
    }

    //POST /unidades/calendarios/agregar: {"unidad_id", "nombre", "url"}. No lo baja en el momento: agregar un
    //calendario no tiene por qué esperar a que responda Booking. Lo sincroniza el cron en los próximos minutos, o
    //el propietario ahí mismo con "Sincronizar ahora", que es donde ve si el enlace sirve.
    public function agregar()
    {
        $datos = Request::datosJson();
        $unidad = PermisosUnidad::delPropietarioOAdministrador($datos['unidad_id'] ?? '');

        $nuevo = $this->validar($datos);
        if (isset($nuevo['error'])) {
            return Respuesta::error($nuevo['error']);
        }

        $pdo = Conexion::obtener();
        $consulta = $pdo->prepare('SELECT COUNT(*) FROM calendarios_externos WHERE unidad_id = ?');
        $consulta->execute([$unidad['id']]);
        if ((int) $consulta->fetchColumn() >= self::MAXIMO_POR_UNIDAD) {
            return Respuesta::error('Esta unidad ya tiene ' . self::MAXIMO_POR_UNIDAD . ' calendarios: borrá uno para agregar otro', 409);
        }

        $consulta = $pdo->prepare('SELECT id FROM calendarios_externos WHERE unidad_id = ? AND url = ?');
        $consulta->execute([$unidad['id'], $nuevo['url']]);
        if ($consulta->fetch() !== false) {
            return Respuesta::error('Ese calendario ya está cargado en esta unidad', 409);
        }

        $pdo->prepare(
            'INSERT INTO calendarios_externos (unidad_id, nombre, url, creado_por) VALUES (?, ?, ?, ?)'
        )->execute([$unidad['id'], $nuevo['nombre'], $nuevo['url'], $_SESSION['usuario']['id']]);
        $id = (int) $pdo->lastInsertId();

        Respuesta::json([
            'ok'         => 'Agregamos el calendario: en unos minutos vamos a bloquear las noches que estén ocupadas',
            'calendario' => $this->uno($id),
        ], 201);
    }

    //POST /unidades/calendarios/borrar: {"calendario_id"}. Se van con él los bloqueos que había creado: son
    //suyos, y sin el calendario no se pueden volver a sincronizar. Los que cargó una persona a mano no se tocan.
    public function borrar()
    {
        $datos = Request::datosJson();
        $calendario = $this->calendarioDelUsuario($datos['calendario_id'] ?? null);
        if ($calendario === null) {
            return Respuesta::error('No encontramos ese calendario', 404);
        }

        Conexion::obtener()->prepare('DELETE FROM calendarios_externos WHERE id = ?')->execute([$calendario['id']]);

        Respuesta::json(['ok' => 'Borramos el calendario y las noches que había bloqueado']);
    }

    //POST /unidades/calendarios/sincronizar: {"unidad_id"} o {"calendario_id"}. Normalmente no hace falta: el
    //cron de las tareas frecuentes los sincroniza solo. Es para cuando el propietario quiere verlo al día ahora.
    public function sincronizar()
    {
        $datos = Request::datosJson();

        if (($datos['calendario_id'] ?? null) !== null) {
            $calendario = $this->calendarioDelUsuario($datos['calendario_id']);
            if ($calendario === null) {
                return Respuesta::error('No encontramos ese calendario', 404);
            }
            $resultados = [SincronizacionDeCalendarios::uno($calendario)];
        } else {
            $unidad = PermisosUnidad::delPropietarioOAdministrador($datos['unidad_id'] ?? '');
            $resultados = SincronizacionDeCalendarios::sincronizar((int) $unidad['id']);
        }

        Respuesta::json(['resultados' => $resultados, 'ok' => $this->resumen($resultados)]);
    }

    //Una frase corta con lo que pasó, para mostrarle al propietario
    private function resumen(array $resultados): string
    {
        if ($resultados === []) {
            return 'Esta unidad no tiene calendarios cargados';
        }
        $fallaron = count(array_filter($resultados, fn (array $r) => $r['error'] !== null));
        $bloqueadas = array_sum(array_column($resultados, 'bloqueadas'));
        $liberadas = array_sum(array_column($resultados, 'liberadas'));

        $partes = [];
        $partes[] = $bloqueadas === 1 ? 'Se bloqueó 1 período' : "Se bloquearon $bloqueadas períodos";
        if ($liberadas > 0) {
            $partes[] = $liberadas === 1 ? 'se liberó 1' : "se liberaron $liberadas";
        }
        if ($fallaron > 0) {
            $partes[] = $fallaron === 1 ? '1 calendario no respondió' : "$fallaron calendarios no respondieron";
        }
        return implode(', ', $partes);
    }

    //El calendario si el usuario puede manejarlo; si no, null. El permiso es el de la unidad.
    private function calendarioDelUsuario(mixed $id): ?array
    {
        $calendarioId = Request::entero($id);
        if ($calendarioId === null) {
            return null;
        }
        $consulta = Conexion::obtener()->prepare('SELECT * FROM calendarios_externos WHERE id = ?');
        $consulta->execute([$calendarioId]);
        $calendario = $consulta->fetch();
        if ($calendario === false) {
            return null;
        }
        PermisosUnidad::delPropietarioOAdministrador((string) $calendario['unidad_id']);//si no puede, corta acá
        return $calendario;
    }

    private function uno(int $id): array
    {
        $consulta = Conexion::obtener()->prepare(
            'SELECT id, nombre, url, ultima_sincronizacion, ultimo_error, ultimo_error_en, noches_bloqueadas
             FROM calendarios_externos WHERE id = ?'
        );
        $consulta->execute([$id]);
        return $this->datosDe($consulta->fetch());
    }

    private function datosDe(array $fila): array
    {
        return [
            'id'                    => (int) $fila['id'],
            'nombre'                => $fila['nombre'],
            'url'                   => $fila['url'],
            'ultima_sincronizacion' => $this->momento($fila['ultima_sincronizacion']),
            'ultimo_error'          => $fila['ultimo_error'],
            'ultimo_error_en'       => $this->momento($fila['ultimo_error_en']),
            'noches_bloqueadas'     => (int) $fila['noches_bloqueadas'],
        ];
    }

    //El nombre y el enlace, o ['error' => '...']
    private function validar(array $datos): array
    {
        $nombre = trim((string) ($datos['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > self::LARGO_NOMBRE) {
            return ['error' => 'Poné un nombre para el calendario, de hasta ' . self::LARGO_NOMBRE . ' caracteres'];
        }

        $url = trim((string) ($datos['url'] ?? ''));
        if (mb_strlen($url) > self::LARGO_URL || !$this->enlaceValido($url)) {
            return ['error' => 'El enlace tiene que ser la dirección http o https del calendario que te da la otra plataforma'];
        }

        return ['nombre' => $nombre, 'url' => $url];
    }

    //Un enlace http o https con dominio. Se rechaza todo lo demás (file://, ftp://, una IP interna): el servidor
    //es el que va a pedir esa dirección, así que no puede ser cualquier cosa que alguien escriba.
    //Esto es solo para avisarle en el momento: el control que importa se hace al bajar el calendario
    //(App\Validacion\DireccionExterna), porque un dominio puede cambiar de IP después de cargarlo.
    private function enlaceValido(string $url): bool
    {
        $partes = parse_url($url);
        if ($partes === false || !in_array(strtolower($partes['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }
        $host = $partes['host'] ?? '';
        if ($host === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        //no se le pide al servidor que se consulte a sí mismo ni a la red interna
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return !in_array(strtolower($host), ['localhost', 'localhost.localdomain'], true);
    }

    //"2026-11-05 12:30:00" (como lo guarda la base, en UTC) → "2026-11-05T12:30:00Z"; null queda en null
    private function momento(?string $fecha): ?string
    {
        return $fecha === null ? null : str_replace(' ', 'T', $fecha) . 'Z';
    }
}
