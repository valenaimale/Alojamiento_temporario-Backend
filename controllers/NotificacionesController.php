<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;

//La campanita: las notificaciones del usuario logueado (las anota App\Validacion\Notificaciones a partir de los
//eventos). Cualquier rol con sesión; cada uno ve y marca solo las suyas.
class NotificacionesController
{
    private const CUANTAS = 20;//las últimas que se muestran en el panel

    //GET /notificaciones: las últimas 20, de la más nueva a la más vieja, y cuántas hay sin leer (de todas)
    public function listar()
    {
        Autorizacion::requiereSesion();
        $usuarioId = (int) $_SESSION['usuario']['id'];

        $consulta = Conexion::obtener()->prepare(
            'SELECT id, creada_en, titulo, mensaje, enlace, reserva_id, leida_en
             FROM notificaciones WHERE usuario_id = ? ORDER BY id DESC LIMIT ' . self::CUANTAS
        );
        $consulta->execute([$usuarioId]);
        $notificaciones = array_map(fn (array $fila) => [
            'id'         => (int) $fila['id'],
            'creada_en'  => str_replace(' ', 'T', $fila['creada_en']) . 'Z',
            'titulo'     => $fila['titulo'],
            'mensaje'    => $fila['mensaje'],
            'enlace'     => $fila['enlace'],
            'reserva_id' => $fila['reserva_id'] === null ? null : (int) $fila['reserva_id'],
            'leida'      => $fila['leida_en'] !== null,
        ], $consulta->fetchAll());

        Respuesta::json(['notificaciones' => $notificaciones, 'sin_leer' => $this->sinLeer($usuarioId)]);
    }

    //GET /notificaciones/sin-leer: solo el número, para el globito de la campanita (lo pide cada minuto)
    public function contarSinLeer()
    {
        Autorizacion::requiereSesion();
        Respuesta::json(['sin_leer' => $this->sinLeer((int) $_SESSION['usuario']['id'])]);
    }

    //POST /notificaciones/leer: {"id": 5} marca esa como leída; sin id, todas. La de otro usuario no se toca (404).
    public function leer()
    {
        Autorizacion::requiereSesion();
        $usuarioId = (int) $_SESSION['usuario']['id'];
        $datos = Request::datosJson();

        $ahora = gmdate('Y-m-d H:i:s');
        if (array_key_exists('id', $datos)) {
            $id = Request::entero($datos['id']);
            $existe = Conexion::obtener()->prepare('SELECT 1 FROM notificaciones WHERE id = ? AND usuario_id = ?');
            $existe->execute([$id, $usuarioId]);
            if ($id === null || $existe->fetchColumn() === false) {
                return Respuesta::error('No encontramos esa notificación', 404);
            }
            Conexion::obtener()->prepare('UPDATE notificaciones SET leida_en = ? WHERE id = ? AND leida_en IS NULL')
                ->execute([$ahora, $id]);
        } else {
            Conexion::obtener()->prepare('UPDATE notificaciones SET leida_en = ? WHERE usuario_id = ? AND leida_en IS NULL')
                ->execute([$ahora, $usuarioId]);
        }

        Respuesta::json(['ok' => 'Listo', 'sin_leer' => $this->sinLeer($usuarioId)]);
    }

    //Cuántas notificaciones sin leer tiene el usuario
    private function sinLeer(int $usuarioId): int
    {
        $consulta = Conexion::obtener()->prepare('SELECT COUNT(*) FROM notificaciones WHERE usuario_id = ? AND leida_en IS NULL');
        $consulta->execute([$usuarioId]);
        return (int) $consulta->fetchColumn();
    }
}
