<?php

namespace Tests\Integracion;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Soporte\ClienteApi;
use Tests\Soporte\Datos;
use Tests\Soporte\EntornoDePrueba;

//Base de los tests de integración: antes de la primera clase prepara la base de prueba y levanta el backend
//(una sola vez por ejecución), y ofrece atajos para registrar usuarios e iniciar sesión.
abstract class CasoDeIntegracion extends TestCase
{
    //Antes de la primera clase de tests: prepara la base de prueba y levanta el backend (una sola vez)
    public static function setUpBeforeClass(): void
    {
        EntornoDePrueba::iniciar();
    }

    //Un "navegador" nuevo, sin cookies
    protected function cliente(): ClienteApi
    {
        return new ClienteApi();
    }

    //Conexión a la base de prueba, para preparar datos o revisar lo que quedó guardado
    protected function pdo(): PDO
    {
        return EntornoDePrueba::pdo();
    }

    //Registra un usuario por la API y crea su cuenta abriendo el enlace, como lo haría la persona desde su mail.
    //Devuelve [el cliente con la sesión ya iniciada, los datos enviados, el usuario que devolvió el back].
    protected function registrar(string $rol = 'huesped', array $cambios = []): array
    {
        $cliente = $this->cliente();
        $datos = Datos::registro($rol, $cambios);
        $respuesta = $cliente->post('/registrarse', $datos);
        $this->assertSame(202, $respuesta->codigo, "No se pudo registrar: {$respuesta->cuerpo}");

        $confirmacion = $cliente->post('/verificar-mail', ['token' => $this->tokenDelRegistro($respuesta->json()['mail'])]);
        $this->assertSame(201, $confirmacion->codigo, "No se pudo crear la cuenta: {$confirmacion->cuerpo}");
        return [$cliente, $datos, $confirmacion->json()['usuario']];
    }

    //El token del enlace que se mandó por mail no se puede leer de la base (se guarda su hash): se reemplaza por uno
    //conocido, que es lo mismo que tener el mail en la mano. Devuelve ese token.
    protected function tokenDelRegistro(string $mail, string $vence = '+24 HOUR'): string
    {
        $token = bin2hex(random_bytes(32));
        [$signo, $cantidad, $unidad] = sscanf($vence, '%1s%d %s');
        $funcion = $signo === '-' ? 'DATE_SUB' : 'DATE_ADD';
        $consulta = $this->pdo()->prepare(
            "UPDATE registros_pendientes SET token_hash = ?, expira_en = $funcion(NOW(), INTERVAL $cantidad $unidad) WHERE mail = ?"
        );
        $consulta->execute([hash('sha256', $token), $mail]);
        $this->assertSame(1, $consulta->rowCount(), "No hay un registro pendiente para $mail");
        return $token;
    }

    //Crea un usuario directo en la base, para los casos que no se pueden armar desde la web
    //(cuentas de backoffice, usuarios sin DNI como los de Google). Devuelve sus datos, con el id.
    protected function crearUsuarioEnBase(string $rol, array $cambios = []): array
    {
        $usuario = array_merge([
            'nombre'      => 'Usuario en Base',
            'mail'        => Datos::mail(),
            'dni'         => Datos::dni(),
            'contrasenia' => password_hash(Datos::CONTRASENIA, PASSWORD_DEFAULT),
            'rol'         => $rol,
        ], $cambios);
        $consulta = $this->pdo()->prepare(
            'INSERT INTO usuarios (nombre, mail, dni, contrasenia, rol) VALUES (:nombre, :mail, :dni, :contrasenia, :rol)'
        );
        $consulta->execute($usuario);
        $usuario['id'] = (int) $this->pdo()->lastInsertId();
        return $usuario;
    }

    //Inicia sesión por la API y devuelve el cliente con la sesión iniciada
    protected function iniciarSesion(string $mail, string $contrasenia = Datos::CONTRASENIA): ClienteApi
    {
        $cliente = $this->cliente();
        $respuesta = $cliente->post('/iniciar-sesion', ['mail' => $mail, 'contrasenia' => $contrasenia]);
        $this->assertSame(200, $respuesta->codigo, "No se pudo iniciar sesión: {$respuesta->cuerpo}");
        return $cliente;
    }

    //La fila completa de un usuario en la base (incluida la contraseña hasheada); el test falla si no existe
    protected function filaUsuario(string $mail): array
    {
        $consulta = $this->pdo()->prepare('SELECT * FROM usuarios WHERE mail = ?');
        $consulta->execute([$mail]);
        $fila = $consulta->fetch();
        $this->assertIsArray($fila, "No existe el usuario $mail en la base");
        return $fila;
    }

    // ---------- Épicas 2 y 3: unidades ----------
    //Arman los datos directo en la base, para que cada test de unidades no dependa de otras rutas.

    //Un propietario (o administrador) con su fila de datos fiscales y bancarios. Devuelve sus datos, con el id.
    protected function crearPropietarioEnBase(array $cambios = []): array
    {
        return $this->crearConDatosFiscales('propietario', 'propietarios', $cambios);
    }

    //Un administrador con su fila de datos fiscales y bancarios. Devuelve sus datos, con el id.
    protected function crearAdministradorEnBase(array $cambios = []): array
    {
        return $this->crearConDatosFiscales('administrador', 'administradores', $cambios);
    }

    //Crea el usuario y su fila en propietarios o administradores (sin IVA y con una billetera válida)
    private function crearConDatosFiscales(string $rol, string $tabla, array $cambios): array
    {
        $usuario = $this->crearUsuarioEnBase($rol, $cambios);
        $consulta = $this->pdo()->prepare(
            "INSERT INTO {$tabla} (usuario_id, cobra_iva, billetera) VALUES (?, 0, ?)"
        );
        $consulta->execute([$usuario['id'], Datos::billetera()]);
        return $usuario;
    }

    //Una unidad en borrador, con la seña y la política por defecto. Devuelve su id.
    protected function crearUnidadEnBase(int $propietarioId, array $cambios = []): int
    {
        $unidad = array_merge([
            'propietario_id'        => $propietarioId,
            'localidad_id'          => 1,
            'nombre'                => 'Cabaña de Prueba',
            'direccion'             => 'Costanera 123',
            'capacidad'             => 4,
            'estado_publicacion'    => 'borrador',
            'porcentaje_sena'       => 20,
            'retencion_mas_de_30'   => 30,
            'retencion_de_15_a_30'  => 50,
            'retencion_menos_de_15' => 70,
        ], $cambios);
        $columnas = implode(', ', array_keys($unidad));
        $marcadores = implode(', ', array_fill(0, count($unidad), '?'));
        $this->pdo()->prepare("INSERT INTO unidades ($columnas) VALUES ($marcadores)")->execute(array_values($unidad));
        return (int) $this->pdo()->lastInsertId();
    }

    //Asigna un administrador a una unidad, con su % de comisión
    protected function asignarAdministradorEnBase(int $unidadId, int $administradorId, float $porcentajeComision = 15): void
    {
        $this->pdo()->prepare('INSERT INTO administraciones (unidad_id, administrador_id, porcentaje_comision) VALUES (?, ?, ?)')
            ->execute([$unidadId, $administradorId, $porcentajeComision]);
    }

    //Carga al titular en el libro de huéspedes de la reserva, directo en la base: el ingreso lo exige.
    protected function cargarTitularEnLibroEnBase(int $reservaId): void
    {
        $this->pdo()->prepare("INSERT INTO huespedes_reserva (reserva_id, orden, es_titular, nombre, tipo_documento, documento, nacionalidad, fecha_nacimiento, domicilio) VALUES (?, 0, 1, 'Titular de prueba', 'DNI', '99000001', 'Argentina', '1990-01-01', 'Calle de prueba 123')")
            ->execute([$reservaId]);
    }

    //El mismo precio para cada noche del rango (las dos fechas incluidas), vigente desde ayer (en UTC, como el backend).
    //Desde ayer y no desde ahora: si un test lo cambia por la API en el mismo segundo, chocaría con la clave primaria.
    protected function cargarPreciosEnBase(int $unidadId, string $desde, string $hasta, float $precio, int $usuarioId): void
    {
        $consulta = $this->pdo()->prepare(
            'INSERT INTO precio_noche (unidad_id, fecha, vigente_desde, precio, creado_por)
             VALUES (?, ?, UTC_TIMESTAMP() - INTERVAL 1 DAY, ?, ?)'
        );
        for ($noche = new \DateTimeImmutable($desde); $noche <= new \DateTimeImmutable($hasta); $noche = $noche->modify('+1 day')) {
            $consulta->execute([$unidadId, $noche->format('Y-m-d'), $precio, $usuarioId]);
        }
    }

    //Precios para todo lo que exige la regla de publicación (desde mañana hasta dentro de 6 meses), con margen: 7 meses
    protected function cargarPreciosParaPublicarEnBase(int $unidadId, int $usuarioId, float $precio = 70000): void
    {
        $this->cargarPreciosEnBase($unidadId, $this->fecha('+1 day'), $this->fecha('+7 months'), $precio, $usuarioId);
    }

    //El faltante de precios que da la regla de publicación cuando faltan $noches noches (6 meses desde mañana)
    protected function faltaPrecio(int $noches): string
    {
        $hasta = implode('/', array_reverse(explode('-', $this->fecha('+6 months'))));
        return "Cargá el precio de todas las noches hasta el $hasta (" . ($noches === 1 ? 'te falta 1' : "te faltan $noches") . ')';
    }

    //Cuántas noches exige la regla de publicación: desde mañana hasta dentro de 6 meses, las dos incluidas
    protected function nochesExigidasParaPublicar(): int
    {
        $manana = new \DateTimeImmutable($this->fecha('+1 day'));
        return (int) $manana->diff(new \DateTimeImmutable($this->fecha('+6 months')))->days + 1;
    }

    //Una foto de la unidad con ese orden (0 = la principal). Devuelve su id.
    protected function agregarFotoEnBase(int $unidadId, int $orden = 0): int
    {
        $this->pdo()->prepare('INSERT INTO fotos_unidad (unidad_id, url, orden) VALUES (?, ?, ?)')
            ->execute([$unidadId, 'https://res.cloudinary.com/ynclnyuh/image/upload/unidades/prueba.jpg', $orden]);
        return (int) $this->pdo()->lastInsertId();
    }

    //Los eventos anotados de una reserva (App\Log\Evento), del primero al último, como [tipo, quién lo hizo (actor_rol)]
    protected function eventosDeLaReserva(int $reservaId): array
    {
        $consulta = $this->pdo()->prepare('SELECT tipo, actor_rol FROM eventos WHERE reserva_id = ? ORDER BY id');
        $consulta->execute([$reservaId]);
        return array_map(fn (array $fila) => [$fila['tipo'], $fila['actor_rol']], $consulta->fetchAll());
    }

    //Le marca a la unidad su punto en el mapa (en Mar de Ajó), que se exige para publicar
    protected function ubicarEnBase(int $unidadId): void
    {
        $this->pdo()->prepare('UPDATE unidades SET latitud = -36.722800, longitud = -56.677200 WHERE id = ?')->execute([$unidadId]);
    }

    //Una temporada de la unidad (alta, media o baja) con su mínimo de noches. Devuelve su id.
    protected function crearTemporadaEnBase(int $unidadId, string $nombre, string $inicio, string $fin, int $minimoNoches = 1): int
    {
        $this->pdo()->prepare('INSERT INTO temporadas (unidad_id, nombre, fecha_inicio, fecha_fin, minimo_noches) VALUES (?, ?, ?, ?, ?)')
            ->execute([$unidadId, $nombre, $inicio, $fin, $minimoNoches]);
        return (int) $this->pdo()->lastInsertId();
    }

    //Un bloqueo de fechas de la unidad (las dos fechas son noches incluidas). Devuelve su id.
    protected function crearBloqueoEnBase(int $unidadId, string $desde, string $hasta, int $usuarioId, string $motivo = 'reserva_externa'): int
    {
        $this->pdo()->prepare('INSERT INTO bloqueos_calendario (unidad_id, fecha_desde, fecha_hasta, motivo, creado_por) VALUES (?, ?, ?, ?, ?)')
            ->execute([$unidadId, $desde, $hasta, $motivo, $usuarioId]);
        return (int) $this->pdo()->lastInsertId();
    }

    //Una fecha relativa a hoy en Argentina, como texto: $this->fecha('+10 days') → "2026-11-06"
    protected function fecha(string $desplazamiento = 'today'): string
    {
        return (new \DateTimeImmutable($desplazamiento, new \DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
    }
}
