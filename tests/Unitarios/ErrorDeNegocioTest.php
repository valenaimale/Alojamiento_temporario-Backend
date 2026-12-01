<?php

//El Router responde un ErrorDeNegocio con su mensaje, su código y sus datos extra, sin pasar por el 500.
//El controlador de prueba tiene que estar en App\Controllers (es donde el Router busca los controladores),
//por eso este archivo declara dos namespaces.

namespace App\Controllers {

    use App\Exceptions\ErrorDeNegocio;

    //Un controlador que solo existe para este test: cada método lanza un ErrorDeNegocio distinto
    class ControladorDePruebaDeNegocio
    {
        //Una regla que no deja seguir, con código y datos extra
        public function conDatos()
        {
            throw new ErrorDeNegocio('Falta pagar el saldo', 409, ['saldo' => '1000.00']);
        }

        //Una regla sin código: tiene que salir 422
        public function simple()
        {
            throw new ErrorDeNegocio('Esas fechas no están libres');
        }
    }
}

namespace Tests\Unitarios {

    use App\Request\Request;
    use App\Router\Router;
    use PHPUnit\Framework\TestCase;

    final class ErrorDeNegocioTest extends TestCase
    {
        //Responde {"error": mensaje} con el código pedido y suma los datos extra
        public function testResponderConSuCodigoYSusDatos(): void
        {
            // Act
            $respuesta = $this->pedir('conDatos');

            // Assert
            $this->assertSame([409, ['error' => 'Falta pagar el saldo', 'saldo' => '1000.00']], $respuesta);
        }

        //Sin código, responde 422 (un error del pedido, no del servidor)
        public function testSinCodigoResponde422(): void
        {
            // Act
            $respuesta = $this->pedir('simple');

            // Assert
            $this->assertSame([422, ['error' => 'Esas fechas no están libres']], $respuesta);
        }

        //Pide GET /prueba-negocio, atendida por ese método del controlador de prueba, y devuelve
        //[código HTTP, cuerpo decodificado]
        private function pedir(string $metodo): array
        {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/prueba-negocio';
            $router = new Router();
            $router->register('GET@/prueba-negocio', "ControladorDePruebaDeNegocio@$metodo");

            ob_start();
            $router->direct(new Request());
            $cuerpo = ob_get_clean();

            return [http_response_code(), json_decode($cuerpo, true)];
        }
    }
}
