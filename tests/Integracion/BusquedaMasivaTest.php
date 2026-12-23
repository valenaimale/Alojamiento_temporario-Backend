<?php

namespace Tests\Integracion;

//La búsqueda calcula todas las unidades juntas (Estadia::calcularVarias) y el detalle, de a una (Estadia::calcular).
//Las reglas están en las dos: este test controla que den lo mismo en cada situación.
final class BusquedaMasivaTest extends CasoDeIntegracion
{
    use EscenaGrupal;

    private const CAMPOS = ['noches', 'importe_sin_descuento', 'porcentaje_descuento', 'precio_total'];

    //Once unidades en situaciones distintas: la búsqueda trae las que el detalle da por disponibles, con los mismos importes
    public function testLaBusquedaCoincideConElDetalleDeCadaUnidad(): void
    {
        // Arrange
        $escena = ['localidad' => $this->localidadNueva(), 'administrador' => $this->crearAdministradorEnBase(), 'propietarias' => [$this->crearPropietarioEnBase()]];
        $propietariaId = $escena['propietarias'][0]['id'];
        $casos = ['libre', 'bloqueo adentro', 'bloqueo que termina el día antes', 'bloqueo que empieza el día del egreso',
            'confirmada', 'confirmada que sale el día del ingreso', 'pendiente vigente', 'pendiente vencida',
            'mínimo sin alcanzar', 'dos escalones de descuento', 'sin precio una noche'];
        $ids = [];
        foreach ($casos as $caso) {
            $ids[$caso] = $this->unidadAdministrada($escena, $escena['localidad']);
        }
        $this->crearBloqueoEnBase($ids['bloqueo adentro'], $this->fecha('+11 days'), $this->fecha('+11 days'), $propietariaId);
        $this->crearBloqueoEnBase($ids['bloqueo que termina el día antes'], $this->fecha('+5 days'), $this->fecha('+9 days'), $propietariaId);
        $this->crearBloqueoEnBase($ids['bloqueo que empieza el día del egreso'], $this->fecha('+15 days'), $this->fecha('+16 days'), $propietariaId);
        $this->crearReserva($ids['confirmada'], '+14 days', '+20 days', 'confirmada');
        $this->crearReserva($ids['confirmada que sale el día del ingreso'], '+8 days', '+10 days', 'confirmada');
        $this->crearReserva($ids['pendiente vigente'], '+10 days', '+12 days', 'pendiente', '+10 minutes');
        $this->crearReserva($ids['pendiente vencida'], '+10 days', '+12 days', 'pendiente', '-1 minute');
        $this->crearTemporadaEnBase($ids['mínimo sin alcanzar'], 'media', $this->fecha('+1 day'), $this->fecha('+12 days'), 2);
        $this->crearTemporadaEnBase($ids['mínimo sin alcanzar'], 'alta', $this->fecha('+13 days'), $this->fecha('+30 days'), 7);
        $descuento = $this->pdo()->prepare('INSERT INTO descuentos_estadia (unidad_id, noches_minimas, porcentaje) VALUES (?, ?, ?)');
        foreach ([[3, 5], [5, 10], [14, 20]] as [$noches, $porcentaje]) {
            $descuento->execute([$ids['dos escalones de descuento'], $noches, $porcentaje]);
        }
        $this->pdo()->prepare('DELETE FROM precio_noche WHERE unidad_id = ? AND fecha = ?')->execute([$ids['sin precio una noche'], $this->fecha('+12 days')]);

        // Act
        $fechas = ['ingreso' => $this->fecha('+10 days'), 'egreso' => $this->fecha('+15 days'), 'personas' => 2];
        $respuesta = $this->cliente()->get('/buscar', ['localidad_id' => $escena['localidad']] + $fechas);
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        $encontradas = array_column($respuesta->json()['unidades'], null, 'id');

        // Assert
        foreach ($ids as $caso => $id) {
            $estadia = $this->cliente()->get('/alojamiento', ['id' => $id] + $fechas)->json()['estadia'];
            $this->assertSame($estadia['disponible'], isset($encontradas[$id]), $caso);
            if ($estadia['disponible']) {
                foreach (self::CAMPOS as $campo) {
                    $this->assertSame($estadia[$campo], $encontradas[$id][$campo], "$caso: $campo");
                }
            }
        }
        $this->assertCount(6, $encontradas);//las otras cinco no se pueden reservar
        $this->assertSame('10.00', $encontradas[$ids['dos escalones de descuento']]['porcentaje_descuento']);
    }

    private function crearReserva(int $unidadId, string $ingreso, string $egreso, string $estado, ?string $expira = null): void
    {
        $this->pdo()->prepare(
            'INSERT INTO reservas (unidad_id, huesped_id, fecha_ingreso, fecha_egreso, cantidad_personas, estado, bloqueo_expira_en, importe_total,
                                   porcentaje_sena, importe_sena, retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15, politica_aceptada_en)
             VALUES (?, ?, ?, ?, 2, ?, ?, 100000, 30, 30000, 0, 50, 100, UTC_TIMESTAMP())'
        )->execute([
            $unidadId, $this->crearUsuarioEnBase('huesped')['id'], $this->fecha($ingreso), $this->fecha($egreso), $estado,
            $expira === null ? null : gmdate('Y-m-d H:i:s', strtotime($expira)),
        ]);
    }
}
