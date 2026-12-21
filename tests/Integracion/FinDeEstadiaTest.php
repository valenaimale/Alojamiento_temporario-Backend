<?php

namespace Tests\Integracion;

//Las estadías que terminaron sin que nadie registrara el egreso se cierran solas al día siguiente de la salida
//(scripts/finalizar-estadias.php, App\Validacion\FinDeEstadia): el huésped deja de verlas en "Próximas" y ya no le
//aparece "Extender estadía". El script corre en un proceso aparte, contra la base de prueba.
final class FinDeEstadiaTest extends CasoDeIntegracion
{
    //La salida fue ayer, con el ingreso registrado y sin egreso: pasa a finalizada, con su evento
    public function testUnaEstadiaTerminadaSinEgresoSeFinaliza(): void
    {
        $escena = $this->escena('-3 days', '-1 day');

        [$codigo, $salida] = $this->correr('--cerrar');

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString("reserva {$escena['reserva']}", $salida);
        $this->assertSame('finalizada', $this->estado($escena['reserva']));
        $consulta = $this->pdo()->prepare("SELECT COUNT(*) FROM eventos WHERE tipo = 'reserva.finalizada_sola' AND reserva_id = ?");
        $consulta->execute([$escena['reserva']]);
        $this->assertSame(1, (int) $consulta->fetchColumn());
    }

    //Al huésped ya no le ofrece extender
    public function testUnaVezFinalizadaNoSePuedeExtender(): void
    {
        $escena = $this->escena('-3 days', '-1 day');
        $huesped = $this->iniciarSesion($escena['huesped']['mail']);
        $this->assertTrue($this->deMisReservas($huesped, $escena['reserva'])['puede_extender']);

        $this->correr('--cerrar');

        $reserva = $this->deMisReservas($huesped, $escena['reserva']);
        $this->assertSame('finalizada', $reserva['estado']);
        $this->assertFalse($reserva['puede_extender']);
    }

    //El día de la salida todavía no: el operador tiene todo ese día para registrar el egreso
    public function testElDiaDeLaSalidaTodaviaNoSeFinaliza(): void
    {
        $escena = $this->escena('-2 days', 'today');

        $this->correr('--cerrar');

        $this->assertSame('confirmada', $this->estado($escena['reserva']));
    }

    //Si tiene una extensión paga, cuenta la salida de la extensión, y al cerrar se cierran las dos
    public function testCuentaLaSalidaDeLaExtension(): void
    {
        $escena = $this->escena('-4 days', '-2 days');
        $extension = $this->reservaEnBase($escena, '-2 days', 'today', $escena['reserva']);

        $this->correr('--cerrar');
        $this->assertSame('confirmada', $this->estado($escena['reserva']));//la extensión sale hoy

        $this->pdo()->prepare('UPDATE reservas SET fecha_egreso = ? WHERE id = ?')->execute([$this->fecha('-1 day'), $extension]);
        $this->correr('--cerrar');
        $this->assertSame('finalizada', $this->estado($escena['reserva']));
        $this->assertSame('finalizada', $this->estado($extension));
    }

    //Sin el ingreso registrado no la toca: de esas se ocupa el no-show
    public function testSinIngresoNoLaToca(): void
    {
        $escena = $this->escena('-3 days', '-1 day', false);

        $this->correr('--cerrar');

        $this->assertSame('confirmada', $this->estado($escena['reserva']));
    }

    //Sin --cerrar solo muestra qué haría
    public function testSinCerrarNoTocaNada(): void
    {
        $escena = $this->escena('-3 days', '-1 day');

        [$codigo, $salida] = $this->correr();

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('[simulacion]', $salida);
        $this->assertSame('confirmada', $this->estado($escena['reserva']));
    }

    // ---------- Ayudas de este test ----------

    //Una reserva confirmada de $ingreso a $egreso (relativos a hoy), con el ingreso registrado si $conIngreso
    private function escena(string $ingreso, string $egreso, bool $conIngreso = true): array
    {
        $propietario = $this->crearPropietarioEnBase();
        $operador = $this->crearUsuarioEnBase('operador');
        $huesped = $this->crearUsuarioEnBase('huesped');
        $unidad = $this->crearUnidadEnBase($propietario['id'], ['operador_id' => $operador['id']]);
        $escena = ['unidad' => $unidad, 'huesped' => $huesped, 'operador' => $operador];
        $escena['reserva'] = $this->reservaEnBase($escena, $ingreso, $egreso);
        if ($conIngreso) {
            $this->pdo()->prepare(
                'INSERT INTO estadias (reserva_id, ingreso_en, ingreso_registrado_en, ingreso_operador_id, ingreso_evento_id)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$escena['reserva'], $this->fecha($ingreso) . ' 18:00:00', $this->fecha($ingreso) . ' 18:05:00',
                $operador['id'], $this->uuid()]);
        }
        return $escena;
    }

    //Una reserva confirmada y paga entera (o una extensión de $extiende). Devuelve su id.
    private function reservaEnBase(array $escena, string $ingreso, string $egreso, ?int $extiende = null): int
    {
        $this->pdo()->prepare(
            "INSERT INTO reservas (unidad_id, huesped_id, extiende_reserva_id, fecha_ingreso, fecha_egreso, cantidad_personas,
                                   estado, importe_total, porcentaje_sena, importe_sena, monto_faltante,
                                   retencion_mas_de_30, retencion_de_15_a_30, retencion_menos_de_15, politica_aceptada_en)
             VALUES (?, ?, ?, ?, ?, 2, 'confirmada', 100000, 100, 100000, 0, 30, 50, 70, UTC_TIMESTAMP())"
        )->execute([$escena['unidad'], $escena['huesped']['id'], $extiende, $this->fecha($ingreso), $this->fecha($egreso)]);
        return (int) $this->pdo()->lastInsertId();
    }

    //El estado de la reserva en la base
    private function estado(int $reservaId): string
    {
        $consulta = $this->pdo()->prepare('SELECT estado FROM reservas WHERE id = ?');
        $consulta->execute([$reservaId]);
        return (string) $consulta->fetchColumn();
    }

    //La reserva como la ve el huésped en GET /reservas/mias
    private function deMisReservas(\Tests\Soporte\ClienteApi $huesped, int $reservaId): array
    {
        $respuesta = $huesped->get('/reservas/mias');
        $this->assertSame(200, $respuesta->codigo, $respuesta->cuerpo);
        foreach ($respuesta->json()['reservas'] as $reserva) {
            if ($reserva['id'] === $reservaId) {
                return $reserva;
            }
        }
        $this->fail("La reserva $reservaId no está en /reservas/mias");
    }

    //Corre el script contra la base de prueba. Devuelve [código de salida, lo que imprimió].
    private function correr(string ...$argumentos): array
    {
        $db = \Tests\Soporte\EntornoDePrueba::datosBase();
        $entorno = array_merge(getenv(), [
            'DB_HOST' => $db['host'], 'DB_PORT' => $db['port'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'], 'DB_NAME' => $db['name'],
        ]);
        $errores = tempnam(sys_get_temp_dir(), 'script');//los logs a un archivo, para no trabar las tuberías
        $proceso = proc_open([PHP_BINARY, RAIZ . '/scripts/finalizar-estadias.php', ...$argumentos],
            [1 => ['pipe', 'w'], 2 => ['file', $errores, 'w']], $tuberias, RAIZ, $entorno);
        $salida = stream_get_contents($tuberias[1]);
        $codigo = proc_close($proceso);
        @unlink($errores);
        return [$codigo, $salida];
    }

    //Un identificador de movimiento como los que manda la app del operador
    private function uuid(): string
    {
        return sprintf('%s-%s-4%s-a%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)),
            substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6)));
    }
}
