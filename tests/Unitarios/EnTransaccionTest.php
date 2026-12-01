<?php

namespace Tests\Unitarios;

use App\Database\Conexion;
use App\Exceptions\ErrorDeNegocio;
use PHPUnit\Framework\TestCase;

//Conexion::enTransaccion: confirma si el trabajo termina bien, vuelve atrás si lanza, y no cierra una transacción
//que abrió otro. Se prueba con una conexión simulada que anota lo que le piden, sin MySQL.
final class EnTransaccionTest extends TestCase
{
    //Si el trabajo termina bien: abre, confirma y devuelve lo que devolvió el trabajo
    public function testConfirmaYDevuelveElResultado(): void
    {
        // Arrange
        $pdo = new PdoQueAnota();

        // Act
        $resultado = Conexion::enTransaccion(fn () => 'listo', $pdo);

        // Assert
        $this->assertSame('listo', $resultado);
        $this->assertSame(['begin', 'commit'], $pdo->pasos);
    }

    //Si el trabajo lanza un ErrorDeNegocio: vuelve atrás y la excepción sigue (la responde el Router)
    public function testVuelveAtrasYDejaSeguirLaExcepcion(): void
    {
        // Arrange
        $pdo = new PdoQueAnota();

        // Act
        try {
            Conexion::enTransaccion(fn () => throw new ErrorDeNegocio('Esa reserva ya venció', 409), $pdo);
            $this->fail('Tenía que dejar seguir la excepción');
        } catch (ErrorDeNegocio $error) {
            // Assert
            $this->assertSame('Esa reserva ya venció', $error->getMessage());
            $this->assertSame(['begin', 'rollback'], $pdo->pasos);
        }
    }

    //Adentro de una transacción ya abierta: corre el trabajo y no abre ni cierra nada (lo hace quien la abrió)
    public function testNoCierraUnaTransaccionAjena(): void
    {
        // Arrange
        $pdo = new PdoQueAnota();
        $pdo->abierta = true;

        // Act
        $resultado = Conexion::enTransaccion(fn () => 7, $pdo);

        // Assert
        $this->assertSame(7, $resultado);
        $this->assertSame([], $pdo->pasos);
    }

    //El trabajo recibe la conexión, para usarla sin volver a pedirla
    public function testLePasaLaConexionAlTrabajo(): void
    {
        // Arrange
        $pdo = new PdoQueAnota();

        // Act
        $recibida = Conexion::enTransaccion(fn (\PDO $conexion) => $conexion, $pdo);

        // Assert
        $this->assertSame($pdo, $recibida);
    }
}

//Una conexión que no se conecta a nada: solo anota begin, commit y rollback
final class PdoQueAnota extends \PDO
{
    public array $pasos = [];
    public bool $abierta = false;

    //No llama al constructor de PDO: no hay base
    public function __construct()
    {
    }

    //Anota que se abrió
    public function beginTransaction(): bool
    {
        $this->pasos[] = 'begin';
        return $this->abierta = true;
    }

    //Anota que se confirmó
    public function commit(): bool
    {
        $this->pasos[] = 'commit';
        $this->abierta = false;
        return true;
    }

    //Anota que se volvió atrás
    public function rollBack(): bool
    {
        $this->pasos[] = 'rollback';
        $this->abierta = false;
        return true;
    }

    //Si hay una transacción abierta
    public function inTransaction(): bool
    {
        return $this->abierta;
    }
}
