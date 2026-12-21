<?php

namespace Tests\Unitarios;

use App\Validacion\PedidoDeBackup;
use PHPUnit\Framework\TestCase;

//Cuándo el cron de Railway le pide un backup a GitHub Actions: solo si el último tiene más de PedidoDeBackup::MINUTOS
//y no hay uno en curso. Las ejecuciones tienen la forma que devuelve la API de GitHub (la más nueva primero).
final class PedidoDeBackupTest extends TestCase
{
    //Si el último backup es reciente, no se pide otro
    public function testConUnBackupRecienteEspera(): void
    {
        $motivo = PedidoDeBackup::motivoParaEsperar([$this->corrida('2026-12-21T15:30:00Z')], $this->ahora('2026-12-21T16:00:00Z'));

        $this->assertSame('el último es de hace 30 minutos', $motivo);
    }

    //Si pasó más de la hora (menos el margen del cron), se pide
    public function testConUnBackupViejoLoPide(): void
    {
        $this->assertNull(PedidoDeBackup::motivoParaEsperar([$this->corrida('2026-12-21T15:00:00Z')], $this->ahora('2026-12-21T15:55:00Z')));
        $this->assertNull(PedidoDeBackup::motivoParaEsperar([$this->corrida('2026-12-20T08:00:00Z')], $this->ahora('2026-12-21T15:55:00Z')));
    }

    //Si hay uno en curso o esperando, no se pide otro aunque el anterior sea viejo
    public function testConUnBackupEnCursoEspera(): void
    {
        $corridas = [$this->corrida('2026-12-21T15:59:00Z', 'queued'), $this->corrida('2026-12-20T08:00:00Z')];

        $this->assertSame('hay un backup en curso', PedidoDeBackup::motivoParaEsperar($corridas, $this->ahora('2026-12-21T16:00:00Z')));
    }

    //Un backup que falló cuenta igual: se reintenta recién en una hora, no cada 10 minutos
    public function testUnBackupFallidoTambienCuenta(): void
    {
        $fallida = $this->corrida('2026-12-21T15:50:00Z', 'completed', 'failure');

        $this->assertNotNull(PedidoDeBackup::motivoParaEsperar([$fallida], $this->ahora('2026-12-21T16:00:00Z')));
    }

    //Sin ninguna ejecución (un repo nuevo), se pide
    public function testSinEjecucionesLoPide(): void
    {
        $this->assertNull(PedidoDeBackup::motivoParaEsperar([], $this->ahora('2026-12-21T16:00:00Z')));
    }

    //Sin el token no hace nada y no falla: los backups los sigue programando GitHub
    public function testSinTokenNoHaceNada(): void
    {
        putenv('GITHUB_TOKEN_BACKUP');

        $this->assertStringStartsWith('Sin GITHUB_TOKEN_BACKUP', PedidoDeBackup::pedirSiHaceFalta());
    }

    //Una ejecución como la devuelve la API de GitHub
    private function corrida(string $creada, string $estado = 'completed', ?string $conclusion = 'success'): array
    {
        return ['created_at' => $creada, 'status' => $estado, 'conclusion' => $conclusion];
    }

    //Un instante en UTC
    private function ahora(string $momento): \DateTimeImmutable
    {
        return new \DateTimeImmutable($momento);
    }
}
