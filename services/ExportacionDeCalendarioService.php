<?php

namespace App\Services;

use App\Repository\EnlaceCalendarioRepository;
use App\Validacion\CalendarioICal;
use App\Validacion\ValidadorFechas;

//Publicar la agenda de una unidad en iCal, para que Booking y Airbnb bloqueen allá las noches vendidas acá. Es la
//vuelta de SincronizacionDeCalendarios (que trae las de allá).
//
//Reglas que importan:
//  - No lleva datos del huésped ni importes: solo "noches ocupadas". El enlace lo puede abrir cualquiera que lo tenga.
//  - Salen las reservas pendientes con el plazo vigente: si después no pagan, desaparecen en la próxima lectura. Es
//    preferible a que se venda allá una noche que acá se está pagando.
//  - NO salen los bloqueos que vinieron de otro calendario. Si se publicaran, una reserva de Booking volvería a Booking
//    como nuestra; al cancelarse allá, cada lado la seguiría viendo ocupada en el otro y no se liberaría nunca.
//    Booking y Airbnb se conectan entre sí directamente.
class ExportacionDeCalendarioService
{
    //La ruta del enlace de la unidad, o null si todavía no lo creó
    public function ruta(int $unidadId): ?string
    {
        $token = EnlaceCalendarioRepository::tokenDe($unidadId);
        return $token === null ? null : self::rutaDe($token);
    }

    //Crea el enlace de la unidad, o lo cambia por otro si ya tenía (el anterior deja de andar). Devuelve la ruta.
    public function crear(int $unidadId): string
    {
        $token = bin2hex(random_bytes(16));
        EnlaceCalendarioRepository::guardar($unidadId, $token);
        return self::rutaDe($token);
    }

    //El calendario iCal de ese token, o null si el enlace no existe
    public function calendario(string $token): ?string
    {
        $unidad = preg_match('/^[0-9a-f]{32}$/', $token) === 1 ? EnlaceCalendarioRepository::unidadDe($token) : null;
        if ($unidad === null) {
            return null;
        }
        $id = (int) $unidad['id'];
        $hoy = ValidadorFechas::hoy()->format('Y-m-d');
        $eventos = [];
        foreach (EnlaceCalendarioRepository::reservasDesde($id, $hoy) as $reserva) {
            $eventos[] = ['uid' => "reserva-{$reserva['id']}@haylugar", 'resumen' => 'HayLugar: reservado'] + $reserva;
        }
        foreach (EnlaceCalendarioRepository::bloqueosPropiosDesde($id, $hoy) as $bloqueo) {
            $eventos[] = ['uid' => "bloqueo-{$bloqueo['id']}@haylugar", 'resumen' => 'HayLugar: no disponible'] + $bloqueo;
        }
        return CalendarioICal::armar($eventos, gmdate('Ymd\THis\Z'));
    }

    //El front le agrega adelante la dirección del back
    private static function rutaDe(string $token): string
    {
        return "/calendario.ics?token=$token";
    }
}
