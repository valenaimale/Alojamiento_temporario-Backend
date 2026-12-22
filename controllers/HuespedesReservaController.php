<?php
namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Autorizacion\PermisosUnidad;
use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\ValidadorFechas;

//El libro de huéspedes (RF-20, RN-06): el registro de quiénes se alojan, que tiene que llevar el alojamiento.
//Lo carga quien recibe a los huéspedes (operador, propietario o administrador de la unidad) desde el día de ingreso
//hasta que se registra el egreso, y es obligatorio para registrar el ingreso. El huésped titular solo lo consulta.
//Lo exportan el propietario y el administrador; el operador lo carga pero no lo descarga.
class HuespedesReservaController
{
    //Los roles que reciben a los huéspedes y por eso cargan el libro
    private const QUIENES_RECIBEN = ['operador', 'propietario', 'administrador'];

    //GET /unidades/libro: las reservas de un mes de la unidad con cuántos huéspedes tiene cargados cada una
    public function deLaUnidad(): void
    {
        $unidad = PermisosUnidad::delPropietarioOAdministrador(Request::parametroGet('unidad_id'));
        header('Cache-Control: no-store');
        $mes = Request::parametroGet('mes');
        $desde = ValidadorFechas::fecha($mes . '-01');
        if (!$desde) { Respuesta::error('Elegí un mes válido'); return; }
        $hasta = $desde->modify('+1 month')->format('Y-m-d');
        $q = Conexion::obtener()->prepare('SELECT r.id, r.estado, r.fecha_ingreso AS ingreso, r.fecha_egreso AS egreso, r.cantidad_personas AS personas, h.nombre AS titular, (SELECT COUNT(*) FROM huespedes_reserva g WHERE g.reserva_id = r.id) AS cargados FROM reservas r JOIN usuarios h ON h.id = r.huesped_id WHERE r.unidad_id = ? AND r.fecha_ingreso < ? AND r.fecha_egreso > ? ORDER BY r.fecha_ingreso, r.id');
        $q->execute([$unidad['id'], $hasta, $desde->format('Y-m-d')]);
        $reservas = $q->fetchAll();
        foreach ($reservas as &$r) foreach (['id', 'personas', 'cargados'] as $c) $r[$c] = (int) $r[$c];
        Respuesta::json(['unidad' => ['id' => (int) $unidad['id'], 'nombre' => $unidad['nombre']], 'reservas' => $reservas]);
    }

    //GET /reservas/huespedes: el libro de una reserva y qué puede hacer con él quien lo pide
    public function ver(): void
    {
        Autorizacion::requiereSesion();
        header('Cache-Control: no-store');
        $reserva = $this->reserva(Request::parametroGet('reserva_id'));
        if (!$reserva) { Respuesta::error('No encontramos esa reserva', 404); return; }
        $filas = $this->filas((int) $reserva['id']);
        Respuesta::json([
            'reserva' => [
                'id' => (int) $reserva['id'], 'alojamiento' => $reserva['unidad_nombre'],
                'unidad_id' => (int) $reserva['unidad_id'],
                'ingreso' => $reserva['fecha_ingreso'], 'egreso' => $reserva['fecha_egreso'],
                'personas' => (int) $reserva['cantidad_personas'], 'estado' => $reserva['estado'],
                'es_titular' => (int) $reserva['huesped_id'] === (int) $_SESSION['usuario']['id'],
                'puede_editar' => $this->puedeEditar($reserva),
                'puede_exportar' => $this->puedeExportar(),
                'ingreso_registrado' => $reserva['ingreso_en'] !== null,
                'version' => (int) $reserva['version_huespedes'],
                'completo' => count($filas) === (int) $reserva['cantidad_personas'],
                'titular' => ['nombre' => $reserva['titular_nombre'], 'dni' => $reserva['titular_dni']],
            ],
            'huespedes' => $filas,
        ], 200, JSON_UNESCAPED_UNICODE);
    }

    //POST /reservas/huespedes: reemplaza la lista completa del libro (el primero es el titular), con control de versión
    public function guardar(): void
    {
        Autorizacion::requiereSesion();
        if (!in_array($_SESSION['usuario']['rol'], self::QUIENES_RECIBEN, true)) {
            Respuesta::error('Los huéspedes los carga quien los recibe en el alojamiento', 403); return;
        }
        header('Cache-Control: no-store');
        $d = Request::datosJson(['huespedes']);
        $filas = $d['huespedes'] ?? null;
        if (!is_array($filas) || !array_is_list($filas) || count($filas) < 1 || count($filas) > 50) {
            Respuesta::error('Agregá al titular y a quienes se alojan, hasta la cantidad reservada'); return;
        }
        $limpias = [];
        $documentos = [];
        foreach ($filas as $i => $fila) {
            if (!is_array($fila) || array_is_list($fila)) { Respuesta::error('Los datos de un huésped no son válidos'); return; }
            $limpia = [];
            foreach (['nombre' => 120, 'tipo_documento' => 20, 'documento' => 30, 'nacionalidad' => 80, 'fecha_nacimiento' => 10, 'domicilio' => 250] as $campo => $max) {
                if (!is_string($fila[$campo] ?? null) || trim($fila[$campo]) === '' || mb_strlen($fila[$campo]) > $max || preg_match('/[\x00-\x1F\x7F]/u', $fila[$campo])) {
                    Respuesta::error('Revisá ' . $campo . ' del huésped ' . ($i + 1)); return;
                }
                $limpia[$campo] = trim($fila[$campo]);
            }
            if (!in_array($limpia['tipo_documento'], ['DNI', 'Pasaporte', 'Otro'], true)) {
                Respuesta::error('Elegí el tipo de documento del huésped ' . ($i + 1)); return;
            }
            $documento = mb_strtoupper(preg_replace('/[\s.\-]/u', '', $limpia['documento']));
            if (($limpia['tipo_documento'] === 'DNI' && !preg_match('/^[0-9]{7,8}$/D', $documento)) || mb_strlen($documento) < 3) {
                Respuesta::error('Revisá el documento del huésped ' . ($i + 1)); return;
            }
            $clave = $limpia['tipo_documento'] . ':' . $documento;
            if (isset($documentos[$clave])) { Respuesta::error('Hay un documento repetido en la reserva'); return; }
            $documentos[$clave] = true;
            $limpia['documento'] = $documento;
            $nacimiento = ValidadorFechas::fecha($limpia['fecha_nacimiento']);
            if (!$nacimiento || $nacimiento > ValidadorFechas::hoy() || $limpia['fecha_nacimiento'] < '1900-01-01') {
                Respuesta::error('Revisá la fecha de nacimiento del huésped ' . ($i + 1)); return;
            }
            // El primer registro siempre corresponde al titular; no se agregan cuentas a los acompañantes.
            $limpia['es_titular'] = $i === 0;
            $limpias[] = $limpia;
        }
        if (!is_int($d['version'] ?? null) || $d['version'] < 0) { Respuesta::error('Volvé a cargar el libro antes de guardar'); return; }
        $pdo = Conexion::obtener();
        $pdo->beginTransaction();
        try {
            $r = $this->reserva($d['reserva_id'] ?? null, true);
            if (!$r) {
                $pdo->rollBack(); Respuesta::error('No encontramos esa reserva', 404); return;
            }
            if (!$this->puedeEditar($r)) { $pdo->rollBack(); Respuesta::error('Los huéspedes se cargan desde el día de ingreso hasta que se registra el egreso, en reservas confirmadas', 409); return; }
            if (count($limpias) > (int) $r['cantidad_personas']) { $pdo->rollBack(); Respuesta::error('La cantidad de huéspedes supera las personas de la reserva'); return; }
            if ((int) $r['version_huespedes'] !== $d['version']) { $pdo->rollBack(); Respuesta::error('El libro cambió en otra pestaña. Conservamos lo que escribiste; recargá para revisar la versión actual.', 409); return; }
            $pdo->prepare('DELETE FROM huespedes_reserva WHERE reserva_id = ?')->execute([$r['id']]);
            $q = $pdo->prepare('INSERT INTO huespedes_reserva (reserva_id, orden, es_titular, nombre, tipo_documento, documento, nacionalidad, fecha_nacimiento, domicilio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($limpias as $i => $fila) {
                $q->execute([$r['id'], $i, (int) $fila['es_titular'], $fila['nombre'], $fila['tipo_documento'], $fila['documento'], $fila['nacionalidad'], $fila['fecha_nacimiento'], $fila['domicilio']]);
            }
            $pdo->prepare('UPDATE reservas SET version_huespedes = version_huespedes + 1 WHERE id = ?')->execute([$r['id']]);
            $pdo->commit();
            Respuesta::json(['ok' => 'Guardamos los huéspedes', 'version' => $d['version'] + 1, 'completo' => count($limpias) === (int) $r['cantidad_personas']]);
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    //GET /reservas/huespedes/exportar: el libro de una reserva en CSV, para el propietario y el administrador
    public function exportar(): void
    {
        Autorizacion::requiereSesion();
        header('Cache-Control: no-store');
        if (!$this->puedeExportar()) { Respuesta::error('No encontramos esa reserva', 404); return; }
        $r = $this->reserva(Request::parametroGet('reserva_id'));
        if (!$r) { Respuesta::error('No encontramos esa reserva', 404); return; }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="huespedes-reserva-' . (int) $r['id'] . '.csv"');
        $salida = fopen('php://output', 'w');
        fwrite($salida, "\xEF\xBB\xBF");
        fputcsv($salida, ['Reserva', 'Alojamiento', 'Ingreso', 'Egreso', 'Titular', 'Nombre', 'Tipo de documento', 'Documento', 'Nacionalidad', 'Nacimiento', 'Domicilio'], ';', '"', '');
        foreach ($this->filas((int) $r['id']) as $fila) {
            $valores = [$r['id'], $r['unidad_nombre'], $r['fecha_ingreso'], $r['fecha_egreso'], $fila['es_titular'] ? 'Sí' : 'No', $fila['nombre'], $fila['tipo_documento'], $fila['documento'], $fila['nacionalidad'], $fila['fecha_nacimiento'], $fila['domicilio']];
            // Evita que una planilla ejecute nombres/domicilios como fórmulas.
            $valores = array_map(fn($v) => preg_match('/^\s*[=+@\-\t\r]/u', (string) $v) ? "'" . $v : $v, $valores);
            fputcsv($salida, $valores, ';', '"', '');
        }
        fclose($salida);
    }

    //La reserva si el usuario la puede ver: el titular, o quien recibe en esa unidad (operador, propietario o
    //administrador). Con $bloquear la traba (FOR UPDATE), igual que el registro del ingreso.
    private function reserva(mixed $id, bool $bloquear = false): array|false
    {
        $numero = Request::entero($id);
        if ($numero === null) return false;
        $usuario = $_SESSION['usuario'];
        $condicion = EstadiasController::condicionDeUnidad($usuario['rol']);
        $recibe = $condicion === null ? '0' : "($condicion)";
        $q = Conexion::obtener()->prepare("SELECT r.*, u.nombre AS unidad_nombre, h.nombre AS titular_nombre, h.dni AS titular_dni, e.ingreso_en, e.egreso_en, $recibe AS recibe FROM reservas r JOIN unidades u ON u.id = r.unidad_id JOIN usuarios h ON h.id = r.huesped_id LEFT JOIN estadias e ON e.reserva_id = r.id WHERE r.id = ?" . ($bloquear ? ' FOR UPDATE' : ''));
        $q->execute($condicion === null ? [$numero] : [$usuario['id'], $numero]); $r = $q->fetch();
        if (!$r) return false;
        $titular = in_array($usuario['rol'], ['huesped', 'propietario'], true) && (int) $r['huesped_id'] === (int) $usuario['id'];
        return $titular || (bool) $r['recibe'] ? $r : false;
    }
    //Lo edita quien recibe, desde el día de ingreso hasta el egreso, en reservas originales confirmadas
    private function puedeEditar(array $r): bool
    {
        return in_array($_SESSION['usuario']['rol'], self::QUIENES_RECIBEN, true) && (bool) $r['recibe']
            && $r['estado'] === 'confirmada' && $r['extiende_reserva_id'] === null && $r['cambio_de_reserva_id'] === null
            && $r['fecha_ingreso'] <= ValidadorFechas::hoy()->format('Y-m-d') && $r['egreso_en'] === null;
    }
    //Descargan el CSV el propietario y el administrador; el operador no se lleva los datos personales
    private function puedeExportar(): bool
    {
        return in_array($_SESSION['usuario']['rol'], ['propietario', 'administrador'], true);
    }
    //Los huéspedes cargados de una reserva, en orden (el primero es el titular)
    private function filas(int $id): array
    {
        $q = Conexion::obtener()->prepare('SELECT es_titular, nombre, tipo_documento, documento, nacionalidad, fecha_nacimiento, domicilio FROM huespedes_reserva WHERE reserva_id = ? ORDER BY orden');
        $q->execute([$id]); $filas = $q->fetchAll();
        foreach ($filas as &$fila) $fila['es_titular'] = (bool) $fila['es_titular'];
        return $filas;
    }
}
