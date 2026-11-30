<?php

namespace Tests\Unitarios;

use App\Mail\ReservaNuevaMail;
use PHPUnit\Framework\TestCase;

//El aviso de una reserva nueva: a quién se le escribe. Un mail por persona, con sus unidades:
//el propietario de cada unidad y el administrador, si tiene. Sin base ni mails: se prueba ReservaNuevaMail::destinatarios.
final class ReservaNuevaMailTest extends TestCase
{
    //Una fila como la que arma la consulta del aviso
    private function fila(int $id, string $unidad, int $propietario, ?int $administrador = null): array
    {
        return [
            'id' => $id, 'unidad' => $unidad, 'huesped' => 'Juan',
            'propietario_id' => $propietario, 'propietario_nombre' => "Propietario $propietario", 'propietario_mail' => "p$propietario@ejemplo.local",
            'administrador_id' => $administrador, 'administrador_nombre' => $administrador === null ? null : "Admin $administrador",
            'administrador_mail' => $administrador === null ? null : "a$administrador@ejemplo.local",
        ];
    }

    //Una reserva común sin administrador: solo el propietario
    public function test_SinAdministradorSoloSeLeEscribeAlPropietario(): void
    {
        // Arrange
        $filas = [$this->fila(1, 'Cabaña', 10)];

        // Act
        $destinatarios = ReservaNuevaMail::destinatarios($filas);

        // Assert
        $this->assertSame([[10, 'propietario', [1]]], $this->resumen($destinatarios));
    }

    //Con administrador: el propietario y el administrador, cada uno con su mail
    public function test_ConAdministradorSeLesEscribeALosDos(): void
    {
        // Arrange
        $filas = [$this->fila(1, 'Cabaña', 10, 20)];

        // Act
        $destinatarios = ReservaNuevaMail::destinatarios($filas);

        // Assert
        $this->assertSame([[10, 'propietario', [1]], [20, 'administrador', [1]]], $this->resumen($destinatarios));
    }

    //Una grupal de dueños distintos con el mismo administrador: un mail por dueño y uno solo para el administrador, con todas
    public function test_EnUnaGrupalSaleUnMailPorPersona(): void
    {
        // Arrange
        $filas = [$this->fila(1, 'Cabaña 1', 10, 20), $this->fila(2, 'Cabaña 2', 11, 20), $this->fila(3, 'Cabaña 3', 10, 20)];

        // Act
        $destinatarios = ReservaNuevaMail::destinatarios($filas);

        // Assert
        $this->assertSame([[10, 'propietario', [1, 3]], [20, 'administrador', [1, 2, 3]], [11, 'propietario', [2]]], $this->resumen($destinatarios));
    }

    //[id de la persona, rol, ids de sus reservas], para comparar fácil
    private function resumen(array $destinatarios): array
    {
        return array_map(fn ($d) => [$d['usuario']['id'], $d['rol'], array_column($d['reservas'], 'id')], $destinatarios);
    }
}
