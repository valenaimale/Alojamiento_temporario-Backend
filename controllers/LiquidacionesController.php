<?php

namespace App\Controllers;

use App\Autorizacion\Autorizacion;
use App\Database\Conexion;
use App\Request\Request;
use App\Request\Respuesta;
use App\Validacion\CambioDeFechas;
use App\Validacion\ComprobanteLiquidacion;
use App\Validacion\Liquidacion;
use App\Validacion\PagoDeLiquidacion;
use App\Validacion\ValidadorFechas;
use App\Validacion\VerificadorBlockchain;

//Las liquidaciones de cada estadía: lo que cobra el propietario (RF-13), lo que cobra el administrador
//por su comisión (RF-09) y el comprobante sin valor fiscal de cada uno (RF-19, RN-25).
//La cuenta está en validacion/Liquidacion.php; acá están los permisos y la forma de la respuesta.
//
//Quién ve qué: el propietario ve el reparto completo de sus unidades, porque es su plata.
//El administrador ve su comisión y el nombre del propietario, pero no los datos fiscales ni el importe final
//del propietario: factura su comisión aparte y no necesita el resto.
class LiquidacionesController
{
    //GET /liquidaciones/mias: las liquidaciones de las unidades del propietario logueado, de la más nueva
    //a la más vieja, con los tres estados (pendiente, retenida por deuda y pagada).
    public function mias()
    {
        Autorizacion::requiere('propietario');

        $filas = $this->buscar('q.propietario_id = ?', [$_SESSION['usuario']['id']]);

        $liquidaciones = [];
        foreach ($filas as $fila) {
            $liquidaciones[] = [
                'id'                             => (int) $fila['id'],
                'estado'                         => $fila['estado'],
                'motivo'                         => $this->motivo($fila),
                'creado_en'                      => $this->momento($fila['creado_en']),
                'liquidada_en'                   => $this->momento($fila['liquidada_en']),
                'transaccion'                    => $this->transaccion($fila),
                'reserva'                        => $this->reservaDe($fila),
                'cobra_iva'                      => (bool) $fila['cobra_iva'],
                'importe_cobrado'                => $fila['importe_cobrado'],
                'porcentaje_iva'                 => $fila['porcentaje_iva'],
                'importe_iva'                    => $fila['importe_iva'],
                'base_comisiones'                => $fila['base_comisiones'],
                'porcentaje_comision_plataforma' => $fila['porcentaje_comision_plataforma'],
                'comision_plataforma'            => $fila['comision_plataforma'],
                'administrador'                  => $this->administradorDe($fila),
                'comision_administrador'         => $fila['comision_administrador'],
                'excepcion'                      => $fila['excepcion'],//lo que le devolvió al huésped de su parte (#65)
                'importe_propietario'            => $fila['importe_propietario'],
                'faltante'                       => $this->faltante($fila),
                'billetera'                      => $fila['propietario_billetera'],
                'faltan_billeteras'              => $this->faltanBilleteras($fila),
            ];
        }

        Respuesta::json(['liquidaciones' => $liquidaciones]);
    }

    //GET /administrador/comisiones: lo que le corresponde al administrador logueado por cada estadía
    //de las unidades que administra (RF-09).
    public function comisiones()
    {
        Autorizacion::requiere('administrador');

        $filas = $this->buscar('q.administrador_id = ?', [$_SESSION['usuario']['id']]);

        $comisiones = [];
        foreach ($filas as $fila) {
            $comisiones[] = [
                'id'                => (int) $fila['id'],
                'estado'            => $fila['estado'],
                'motivo'            => $this->motivo($fila),
                'creado_en'         => $this->momento($fila['creado_en']),
                'liquidada_en'      => $this->momento($fila['liquidada_en']),
                'transaccion'       => $this->transaccion($fila),
                'reserva'           => $this->reservaDe($fila),
                'propietario'       => $fila['propietario'],
                'base_comisiones'   => $fila['base_comisiones'],
                'porcentaje'        => $fila['porcentaje_comision_administrador'],
                'comision'          => $fila['comision_administrador'],
                'faltante'          => $this->faltante($fila),
                'billetera'         => $fila['administrador_billetera'],
                'faltan_billeteras' => $this->faltanBilleteras($fila),
            ];
        }

        Respuesta::json(['comisiones' => $comisiones]);
    }

    //GET /liquidaciones/comprobante?id=5: el comprobante SIN VALOR FISCAL de una liquidación (RN-25).
    //Lo pueden pedir el propietario de la unidad, el administrador de esa liquidación y el backoffice.
    //Según quién lo pide, trae el comprobante del propietario (el reparto completo) o el del administrador
    //(solo su comisión, con su condición fiscal, para facturarla aparte: RF-19).
    public function comprobante()
    {
        Autorizacion::requiereSesion();

        $id = Request::enteroDeLaUrl('id');
        $rol = $_SESSION['usuario']['rol'];
        $usuarioId = (int) $_SESSION['usuario']['id'];

        $fila = false;
        if ($id !== null) {
            //la liquidación de otro "no existe" (404), así nadie averigua importes ajenos probando números
            $condicion = match ($rol) {
                'propietario'   => 'q.id = ? AND q.propietario_id = ?',
                'administrador' => 'q.id = ? AND q.administrador_id = ?',
                'backoffice'    => 'q.id = ?',
                default         => null,
            };
            if ($condicion === null) {
                return Respuesta::error('No tenés permiso para ver este comprobante', 403);
            }
            $parametros = $rol === 'backoffice' ? [$id] : [$id, $usuarioId];
            $fila = $this->buscar($condicion, $parametros)[0] ?? false;
        }
        if ($fila === false) {
            return Respuesta::error('No encontramos ese comprobante', 404);
        }

        //el backoffice ve el del propietario, que es el que tiene todo el reparto
        $comprobante = $rol === 'administrador'
            ? $this->comprobanteDelAdministrador($fila)
            : $this->comprobanteDelPropietario($fila);

        Respuesta::json(['comprobante' => $comprobante]);
    }

    //GET /backoffice/liquidaciones: todas las liquidaciones, de la más nueva a la más vieja, para que el backoffice
    //las pueda generar y pagar a mano sin esperar al cron. Trae también cuántas reservas están listas para liquidarse
    //y todavía no se liquidaron ('sin_liquidar'): son las que crea el botón "Generar".
    //Por cada una, 'situacion' dice qué se puede hacer:
    //  - 'para_pagar': pendiente, con las billeteras cargadas y sin pagos anotados: se puede pagar;
    //  - 'saliendo': ya se mandó (o la está mandando el cron) y falta que se confirme en la red;
    //  - 'sin_billetera': falta la billetera del propietario o del administrador (#44);
    //  - 'retenida': retenida por deuda (RN-16);
    //  - 'pagada'.
    public function todas()
    {
        Autorizacion::requiere('backoffice');

        $liquidaciones = [];
        foreach ($this->buscar('1 = 1', []) as $fila) {
            $liquidaciones[] = [
                'id'                     => (int) $fila['id'],
                'estado'                 => $fila['estado'],
                'situacion'              => $this->situacion($fila),
                'motivo'                 => $this->motivo($fila),
                'creado_en'              => $this->momento($fila['creado_en']),
                'liquidada_en'           => $this->momento($fila['liquidada_en']),
                'transaccion'            => $this->transaccion($fila),
                'reserva'                => $this->reservaDe($fila),
                'propietario'            => $fila['propietario'],
                'administrador'          => $fila['administrador'],
                //lo que pagó el huésped y lo que se le devolvió (en una cancelación): pagado = devuelto + importe_cobrado,
                //e importe_cobrado = propietario + administrador + plataforma + excepción
                'pagado_huesped'         => $this->pesos($fila['pagado_huesped']),
                'devuelto_huesped'       => $this->pesos($fila['devuelto_huesped']),
                'importe_cobrado'        => $fila['importe_cobrado'],
                'importe_propietario'    => $fila['importe_propietario'],
                'comision_administrador' => $fila['comision_administrador'],
                'comision_plataforma'    => $fila['comision_plataforma'],
                'excepcion'              => $fila['excepcion'],
                'faltante'               => $this->faltante($fila),
                'faltan_billeteras'      => $this->faltanBilleteras($fila),
            ];
        }

        Respuesta::json(['liquidaciones' => $liquidaciones, 'sin_liquidar' => count(Liquidacion::reservasSinLiquidar())]);
    }

    //Qué se puede hacer con la liquidación (ver todas())
    private function situacion(array $fila): string
    {
        return match (true) {
            $fila['estado'] === 'pagada'             => 'pagada',
            $fila['estado'] === 'retenida_por_deuda' => 'retenida',
            (bool) $fila['tiene_pagos']              => 'saliendo',
            $this->faltanBilleteras($fila) !== []    => 'sin_billetera',
            default                                  => 'para_pagar',
        };
    }

    //POST /liquidaciones/generar: calcula y guarda las liquidaciones de las estadías que todavía no se liquidaron.
    //Solo el backoffice: es la plataforma la que liquida, no el propietario.
    //Es idempotente: pedirla dos veces no duplica nada.
    public function generar()
    {
        Autorizacion::requiere('backoffice');

        $generadas = 0;
        foreach (Liquidacion::reservasSinLiquidar() as $reservaId) {
            if (Liquidacion::generar($reservaId) !== null) {
                $generadas++;
            }
        }

        Respuesta::json([
            'ok'        => $generadas === 0 ? 'No había estadías sin liquidar' : "Se liquidaron $generadas estadías",
            'generadas' => $generadas,
        ]);
    }

    //POST /liquidaciones/pagar: {"liquidacion_id"}. El backoffice paga una liquidación: la plataforma llama a
    //liquidar() del contrato y cada uno recibe su parte en su billetera (PagoDeLiquidacion, decisiones #58 a #61).
    //Normalmente no hace falta: el cron de las tareas frecuentes paga solo las pendientes (scripts/pagar-liquidaciones.php).
    //No se paga una retenida por deuda (RN-16) ni una cuyo propietario o administrador no cargó su billetera (#44).
    public function pagar()
    {
        Autorizacion::requiere('backoffice');
        $datos = Request::datosJson();

        $id = Request::entero($datos['liquidacion_id'] ?? null);
        if ($id === null) {
            return Respuesta::error('No encontramos esa liquidación', 404);
        }

        $resultado = PagoDeLiquidacion::pagar($id);
        if ($resultado['codigo'] >= 400) {
            return Respuesta::error($resultado['mensaje'], $resultado['codigo']);
        }
        Respuesta::json(['ok' => $resultado['mensaje'], 'tx_hash' => $resultado['tx_hash']], $resultado['codigo']);
    }

    //Quiénes de esta liquidación todavía no cargaron su billetera de cobro (#42 y #44 de docs/pagos-decisiones.md).
    //Mientras falte alguna, la liquidación queda pendiente: liquidar() del contrato le manda a cada uno su parte
    //a SU billetera, y no hay a dónde mandarla. El ETH sigue retenido en el contrato, que es lo seguro.
    private function faltanBilleteras(array $fila): array
    {
        return PagoDeLiquidacion::faltanBilleteras($fila);
    }

    //Por qué se liquida:
    //  - 'cancelacion': lo que retuvo la política de una cancelada (#57);
    //  - 'no_show': lo retenido porque el huésped no se presentó (#67). Se reparte igual que una cancelación,
    //    pero se le muestra aparte: el propietario entiende por qué cobró sin que nadie se alojara;
    //  - 'extension': las noches extra de una estadía en curso, que son una reserva propia (#70);
    //  - 'cambio_de_fechas': lo pagado en el momento al cambiar las fechas de una reserva (RF-27), en su reserva de pago;
    //  - 'estadia': lo normal, el huésped ingresó.
    private function motivo(array $fila): string
    {
        return match (true) {
            $fila['reserva_estado'] === 'cancelada'     => 'cancelacion',
            $fila['reserva_estado'] === 'no_show'       => 'no_show',
            $fila['extiende_reserva_id'] !== null       => 'extension',
            $fila['cambio_de_reserva_id'] !== null      => 'cambio_de_fechas',
            default                                     => 'estadia',
        };
    }

    //Cuánto falta cobrar (RN-16), o null. Una cancelada y un no-show no deben nada: se liquida lo que se retuvo.
    private function faltante(array $fila): ?string
    {
        return Liquidacion::faltante(
            $fila['importe_total'],
            $fila['importe_cobrado'],
            in_array($fila['reserva_estado'], ['cancelada', 'no_show'], true)
        );
    }

    //La transacción de liquidar() que la pagó, para verla en BaseScan, o null si todavía no salió.
    //'simulado': true si salió en la red de prueba local (no existe en ningún explorador).
    private function transaccion(array $fila): ?array
    {
        if ($fila['tx_hash'] === null) {
            return null;
        }
        return [
            'tx_hash'  => $fila['tx_hash'],
            'red'      => (int) $fila['tx_red'],
            'simulado' => (int) $fila['tx_red'] !== VerificadorBlockchain::RED_BASE_SEPOLIA,
            'enlace'   => ComprobanteLiquidacion::enlaceDeTransaccion($fila['tx_hash'], (int) $fila['tx_red']),
        ];
    }

    //Las liquidaciones que cumplen la condición, con su reserva, su unidad y los datos fiscales de las partes,
    //de la más nueva a la más vieja.
    private function buscar(string $condicion, array $parametros): array
    {
        $consulta = Conexion::obtener()->prepare(
            "SELECT q.id, q.reserva_id, q.estado, q.cobra_iva, q.creado_en, q.liquidada_en, q.administrador_id,
                    q.importe_cobrado, q.porcentaje_iva, q.importe_iva, q.base_comisiones,
                    q.porcentaje_comision_plataforma, q.comision_plataforma,
                    q.porcentaje_comision_administrador, q.comision_administrador, q.excepcion, q.importe_propietario,
                    r.estado AS reserva_estado, r.fecha_ingreso, r.fecha_egreso, r.cantidad_personas,
                    r.cancelada_en, r.cancelada_por, r.motivo_cancelacion, r.excepcion_en, r.fecha_cobro,
                    r.retencion_mas_de_30, r.retencion_de_15_a_30, r.retencion_menos_de_15,
                    " . CambioDeFechas::importePropio('r') . " AS importe_total,
                    r.extiende_reserva_id, r.cambio_de_reserva_id,
                    t.tx_hash, t.red AS tx_red,
                    (SELECT COALESCE(SUM(g.monto_pesos), 0) FROM pagos g
                      WHERE g.reserva_id = q.reserva_id AND g.tipo IN ('sena', 'saldo') AND g.estado = 'confirmado') AS pagado_huesped,
                    (SELECT COALESCE(SUM(g.monto_pesos), 0) FROM pagos g
                      WHERE g.reserva_id = q.reserva_id AND g.tipo = 'devolucion' AND g.estado <> 'fallido') AS devuelto_huesped,
                    EXISTS (SELECT 1 FROM pagos e WHERE e.reserva_id = q.reserva_id
                              AND e.tipo IN (" . PagoDeLiquidacion::TIPOS . ")) AS tiene_pagos,
                    u.id AS unidad_id, u.nombre AS unidad, l.nombre AS localidad, l.provincia,
                    h.nombre AS huesped,
                    pu.nombre AS propietario, pu.dni AS propietario_dni,
                    p.cuit AS propietario_cuit, p.razon_social AS propietario_razon_social,
                    p.domicilio_fiscal AS propietario_domicilio, p.billetera AS propietario_billetera,
                    au.nombre AS administrador, au.dni AS administrador_dni,
                    a.cobra_iva AS administrador_cobra_iva, a.cuit AS administrador_cuit,
                    a.razon_social AS administrador_razon_social, a.domicilio_fiscal AS administrador_domicilio,
                    a.billetera AS administrador_billetera
             FROM liquidaciones q
             JOIN reservas r ON r.id = q.reserva_id
             JOIN unidades u ON u.id = r.unidad_id
             JOIN localidades l ON l.id = u.localidad_id
             JOIN usuarios h ON h.id = r.huesped_id
             JOIN usuarios pu ON pu.id = q.propietario_id
             JOIN propietarios p ON p.usuario_id = q.propietario_id
             LEFT JOIN usuarios au ON au.id = q.administrador_id
             LEFT JOIN administradores a ON a.usuario_id = q.administrador_id
             LEFT JOIN (SELECT reserva_id, MAX(tx_hash) AS tx_hash, MAX(red) AS red FROM pagos
                        WHERE tipo = 'liquidacion' AND estado = 'confirmado' GROUP BY reserva_id) t ON t.reserva_id = q.reserva_id
             WHERE $condicion
             ORDER BY q.creado_en DESC, q.id DESC"
        );
        $consulta->execute($parametros);
        return $consulta->fetchAll();
    }

    //El comprobante del propietario: todo lo que pidió el contador (RN-25)
    private function comprobanteDelPropietario(array $fila): array
    {
        return [
            'para'                           => 'propietario',
            'numero'                         => (int) $fila['id'],
            'estado'                         => $fila['estado'],
            'motivo'                         => $this->motivo($fila),
            'cancelacion'                    => ComprobanteLiquidacion::cancelacion($fila),
            'politica'                       => ComprobanteLiquidacion::politica($fila),
            'creado_en'                      => $this->momento($fila['creado_en']),
            'liquidada_en'                   => $this->momento($fila['liquidada_en']),
            'transaccion'                    => $this->transaccion($fila),
            'reserva'                        => $this->reservaDe($fila),
            'propietario'                    => [
                'nombre'           => $fila['propietario'],
                'dni'              => $fila['propietario_dni'],
                'cuit'             => $fila['propietario_cuit'],
                'razon_social'     => $fila['propietario_razon_social'],
                'domicilio_fiscal' => $fila['propietario_domicilio'],
                'cobra_iva'        => (bool) $fila['cobra_iva'],   //la condición fiscal del momento de liquidar
                'billetera'        => $fila['propietario_billetera'],   //null si todavía no la cargó (#44)
            ],
            //con su DNI: si no tiene CUIT, el comprobante lo identifica por el DNI (lo pidió el contador)
            'administrador'                  => $this->administradorDe($fila) === null
                ? null
                : $this->administradorDe($fila) + ['dni' => $fila['administrador_dni']],
            'importe_cobrado'                => $fila['importe_cobrado'],
            'porcentaje_iva'                 => $fila['porcentaje_iva'],
            'importe_iva'                    => $fila['importe_iva'],
            'base_comisiones'                => $fila['base_comisiones'],
            'porcentaje_comision_plataforma' => $fila['porcentaje_comision_plataforma'],
            'comision_plataforma'            => $fila['comision_plataforma'],
            'comision_administrador'         => $fila['comision_administrador'],
            'excepcion'                      => $fila['excepcion'],//lo que le devolvió al huésped de su parte (#65)
            'excepcion_en'                   => $this->momento($fila['excepcion_en']),
            'importe_propietario'            => $fila['importe_propietario'],
            'faltante'                       => $this->faltante($fila),
            'faltan_billeteras'              => $this->faltanBilleteras($fila),
            'sin_valor_fiscal'               => true,
        ];
    }

    //El comprobante del administrador: solo su comisión, con SU condición fiscal, porque la factura aparte (RF-19)
    private function comprobanteDelAdministrador(array $fila): array
    {
        return [
            'para'              => 'administrador',
            'numero'            => (int) $fila['id'],
            'estado'            => $fila['estado'],
            'motivo'            => $this->motivo($fila),
            'cancelacion'       => ComprobanteLiquidacion::cancelacion($fila),
            'politica'          => ComprobanteLiquidacion::politica($fila),
            'creado_en'         => $this->momento($fila['creado_en']),
            'liquidada_en'      => $this->momento($fila['liquidada_en']),
            'transaccion'       => $this->transaccion($fila),
            'reserva'           => $this->reservaDe($fila),
            'propietario'       => ['nombre' => $fila['propietario']],
            'administrador'     => [
                'nombre'           => $fila['administrador'],
                'dni'              => $fila['administrador_dni'],
                'cuit'             => $fila['administrador_cuit'],
                'razon_social'     => $fila['administrador_razon_social'],
                'domicilio_fiscal' => $fila['administrador_domicilio'],
                'cobra_iva'        => (bool) $fila['administrador_cobra_iva'],
                'porcentaje'       => $fila['porcentaje_comision_administrador'],
                'billetera'        => $fila['administrador_billetera'],   //null si todavía no la cargó (#44)
            ],
            'base_comisiones'   => $fila['base_comisiones'],
            'comision'          => $fila['comision_administrador'],
            'faltante'          => $this->faltante($fila),
            'faltan_billeteras' => $this->faltanBilleteras($fila),
            //sin estos datos no puede facturar su comisión aparte (RF-19): el comprobante se lo avisa
            'faltan_datos_para_facturar' => ComprobanteLiquidacion::faltanDatosParaFacturar(
                $fila['administrador_cuit'],
                $fila['administrador_dni']
            ),
            'sin_valor_fiscal'  => true,
        ];
    }

    //Los datos de la reserva que liquida (los mismos en los listados y en el comprobante).
    //Si la liquidación es de una extensión (#70), 'extiende_reserva_id' dice a qué reserva se le agregaron esas
    //noches: el comprobante muestra las noches de la extensión, que son las de su propia reserva, y el propietario
    //ve que ese cobro es el de las noches extra y no una estadía nueva.
    private function reservaDe(array $fila): array
    {
        return [
            'id'            => (int) $fila['reserva_id'],
            'estado'        => $fila['reserva_estado'],//cómo terminó: finalizada, cancelada o no_show
            'extiende_reserva_id' => $fila['extiende_reserva_id'] === null ? null : (int) $fila['extiende_reserva_id'],
            //si es lo pagado al cambiar las fechas (RF-27), la reserva que cambió; null si no
            'cambio_de_reserva_id' => $fila['cambio_de_reserva_id'] === null ? null : (int) $fila['cambio_de_reserva_id'],
            'ingreso'       => $fila['fecha_ingreso'],
            'egreso'        => $fila['fecha_egreso'],
            'noches'        => ValidadorFechas::noches(ValidadorFechas::fecha($fila['fecha_ingreso']), ValidadorFechas::fecha($fila['fecha_egreso'])),
            'personas'      => (int) $fila['cantidad_personas'],
            'importe_total' => $fila['importe_total'],
            'huesped'       => $fila['huesped'],
            'unidad'        => [
                'id'        => (int) $fila['unidad_id'],
                'nombre'    => $fila['unidad'],
                'localidad' => $fila['localidad'],
                'provincia' => $fila['provincia'],
            ],
        ];
    }

    //El administrador de la liquidación con su comisión, o null si la unidad era de autogestión
    private function administradorDe(array $fila): ?array
    {
        if ($fila['administrador'] === null) {
            return null;
        }
        return [
            'nombre'     => $fila['administrador'],
            'cuit'       => $fila['administrador_cuit'],
            'cobra_iva'  => (bool) $fila['administrador_cobra_iva'],
            'porcentaje' => $fila['porcentaje_comision_administrador'],
            'billetera'  => $fila['administrador_billetera'],   //null si todavía no la cargó (#44)
        ];
    }

    //Una suma de la base ("59500.00", o "0" si salió de COALESCE) con dos decimales, como los demás importes.
    //Con bcadd y no con float: los importes tienen que cerrar al centavo (RNF-22).
    private function pesos(string|int $monto): string
    {
        return bcadd((string) $monto, '0', 2);
    }

    //"2026-11-05 12:30:00" (como lo guarda la base, en UTC) → "2026-11-05T12:30:00Z"; null queda en null
    private function momento(?string $fecha): ?string
    {
        return $fecha === null ? null : str_replace(' ', 'T', $fecha) . 'Z';
    }
}
