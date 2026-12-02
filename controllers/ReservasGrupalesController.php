<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Services\ReservaGrupalService;
use App\Validacion\Estadia;

//La reserva grupal del huésped (US4.4): reservar varias unidades de una grupal y pagarlas juntas.
//Solo la parte HTTP: exige el rol, valida la forma de lo que manda el front y responde. Las reglas y los pasos están
//en ReservaGrupalService (ver docs/arquitectura.md y docs/api/reserva-grupal.md); si una regla no deja seguir, el
//service lanza un ErrorDeNegocio y lo responde el Router.
class ReservasGrupalesController
{
    private const TIPOS = ['sena', 'saldo'];

    //POST /reservas/grupal/crear: {"grupal_id", "ingreso", "egreso", "personas", "unidad_ids": [..], "acepta_politica": true}
    //Reserva las unidades elegidas de la grupal: un grupo con una reserva pendiente por unidad, con los 10 minutos para
    //pagar la seña de todas juntas.
    public function crear()
    {
        Autorizacion::requiere('huesped');
        Autorizacion::requiereMailVerificado();
        if (trim((string) ($_SESSION['usuario']['dni'] ?? '')) === '') {
            return Respuesta::error('Completá tu DNI para reservar');
        }
        $datos = Request::datosJson(['unidad_ids']);

        $grupalId = Request::entero($datos['grupal_id'] ?? null);
        if ($grupalId === null) {
            return Respuesta::error('No encontramos esa reserva grupal', 404);
        }
        $fechas = Estadia::validarFechas((string) ($datos['ingreso'] ?? ''), (string) ($datos['egreso'] ?? ''));
        if (isset($fechas['error'])) {
            return Respuesta::error($fechas['error']);
        }
        $personas = Request::entero($datos['personas'] ?? null, 1, 50);
        if ($personas === null) {
            return Respuesta::error('Indicá cuántas personas van a ser (de 1 a 50)');
        }
        $unidadIds = $this->ids($datos['unidad_ids'] ?? null);
        if ($unidadIds === null) {
            return Respuesta::error('Elegí las unidades que querés reservar');
        }
        if (($datos['acepta_politica'] ?? null) !== true) {
            return Respuesta::error('Para reservar tenés que aceptar la política de cancelación de cada unidad');
        }

        Respuesta::json((new ReservaGrupalService())->crear((int) $_SESSION['usuario']['id'], $grupalId, $fechas, $personas, $unidadIds), 201);
    }

    //GET /pagos/grupo/sena?grupo_id=3: cuánto es la seña del grupo (en pesos y en wei, en total y por reserva),
    //hasta cuándo se puede pagar y lo que necesita el front para llamar a pagarSenaGrupal(ids, montos).
    public function sena()
    {
        $this->datosParaPagar('sena');
    }

    //GET /pagos/grupo/saldo?grupo_id=3: lo mismo para el saldo de las unidades que siguen vigentes (pagarSaldoGrupal),
    //con la fecha de cobro del grupo (la más temprana) y el último día para pagarlo.
    public function saldo()
    {
        $this->datosParaPagar('saldo');
    }

    //POST /pagos/grupo/confirmar: {"grupo_id", "tx_hash", "tipo": "sena"|"saldo"}. Verifica la transacción del pago
    //grupal: confirmada (200), todavía no está en un bloque (202) o fallida (402). Ver ReservaGrupalService::confirmar.
    public function confirmar()
    {
        Autorizacion::requiere('huesped');
        $datos = Request::datosJson();

        $txHash = $datos['tx_hash'] ?? null;
        if (!is_string($txHash) || preg_match('/^0x[0-9a-fA-F]{64}$/', $txHash) !== 1) {
            return Respuesta::error('El hash de la transacción no es válido');
        }
        $tipo = $datos['tipo'] ?? null;
        if (!in_array($tipo, self::TIPOS, true)) {
            return Respuesta::error('El tipo de pago tiene que ser sena o saldo');
        }

        $resultado = (new ReservaGrupalService())->confirmar(
            $_SESSION['usuario'],
            Request::entero($datos['grupo_id'] ?? null),
            strtolower($txHash),//el mismo hash en mayúsculas es la misma transacción
            $tipo,
        );
        Respuesta::json($resultado->cuerpo, $resultado->codigo);
    }

    //Responde lo que necesita el front para pagar la seña o el saldo del grupo
    private function datosParaPagar(string $tipo)
    {
        Autorizacion::requiere('huesped');
        $grupoId = Request::entero(Request::parametroGet('grupo_id'));

        Respuesta::json((new ReservaGrupalService())->datosParaPagar((int) $_SESSION['usuario']['id'], $grupoId, $tipo));
    }

    //Los ids elegidos como lista de enteros sin repetir, o null si no es una lista de números
    private function ids(mixed $lista): ?array
    {
        if (!is_array($lista) || !array_is_list($lista) || $lista === []) {
            return null;
        }
        $ids = [];
        foreach ($lista as $id) {
            $entero = Request::entero($id);
            if ($entero === null) {
                return null;
            }
            $ids[$entero] = $entero;
        }
        return array_values($ids);
    }
}
