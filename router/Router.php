<?php

namespace App\Router;
use App\Request\Request;
use App\Exceptions\RouteNotFoundException;
use App\Exceptions\DatosInvalidosException;
use App\Exceptions\ErrorDeNegocio;
use App\Request\Respuesta;
use App\Log\Log;

//El Router recibe cada petición, busca qué controlador y qué método la atienden (por método HTTP y ruta)
//y lo ejecuta. Si algo falla, responde el error que corresponde (404, 422 o 500) y lo deja en el log.
//Un ErrorDeNegocio (lo lanzan los services y los models) se responde con su mensaje y su código, sin log.
class Router {
    private $routes = [];
    public string $notFound = 'not_found';
    public string $internalError = 'internal_error';
    public string $datosInvalidos = 'datos_invalidos';
    
    //Registra las rutas internas de los errores (no las pide nadie desde afuera: las usa direct())
    public function __construct(){
        $this->register($this->notFound,  'ErrorController@notFound');
        $this->register($this->internalError,  'ErrorController@internalError');
        $this->register($this->datosInvalidos,  'ErrorController@datosInvalidos');
    }

    //Crea el controlador y ejecuta su método
    public function call($controller, $action){
        $controller_name = "App\\Controllers\\{$controller}";
        $objController = new $controller_name;
        $objController->$action();
    }

    //Si la ruta existe ("GET@/buscar"). La usa la medición de los pedidos para no crear una serie por cada ruta inventada
    public function existe(string $clavemethodmaspath): bool
    {
        return array_key_exists($clavemethodmaspath, $this->routes);
    }

    //Devuelve [controlador, método] de una ruta, o lanza RouteNotFoundException si no existe
    public function getController($clavemethodmaspath){
        if(!array_key_exists($clavemethodmaspath, $this->routes)){
            throw new RouteNotFoundException("No existe ruta para este path");
        }
        return $valorControllerYAction = explode("@", $this->routes[$clavemethodmaspath]);
    }    

    //Atiende la petición: ejecuta el controlador de la ruta y, si algo falla, la respuesta de error que corresponda
    public function direct(Request $request){
        $clavemethodmaspath = $request->route();//obtengo de la request el method_http + la url solicitada por el usuario

        try{
            $valorcontrolleraction = $this->getController($clavemethodmaspath);//intento obtener el controlador + la accion a realizar por el mismo
            $this->call($valorcontrolleraction[0], $valorcontrolleraction[1]);
        }
        catch (RouteNotFoundException $e){
            $valorcontrolleraction = $this->getController($this->notFound);//si salta la exception de que no se encontro la ruta, intenta obtener
            //controlador + accion a realizar para el caso de una ruta no encontrada
            $this->call($valorcontrolleraction[0], $valorcontrolleraction[1]);
        }

        catch (DatosInvalidosException $e){//los datos no tienen la forma esperada: es un error del cliente (422), no del servidor
            $valorcontrolleraction = $this->getController($this->datosInvalidos);
            $this->call($valorcontrolleraction[0], $valorcontrolleraction[1]);
        }

        catch (ErrorDeNegocio $e){//una regla del negocio no deja hacerlo: el mensaje es para el usuario y no es un error del servidor
            Respuesta::error($e->getMessage(), $e->codigoHttp(), $e->extra());
        }

        catch (\Throwable $e){//Throwable atrapa tanto Exception como Error (ej: clase o metodo inexistente)
            Log::error('Error no controlado', $e);//el error real queda en el log (JSON); al usuario solo le llega el mensaje generico
            $valorcontrolleraction = $this->getController($this->internalError);//si salta la exception, intenta obtener
            //controlador + accion a realizar para el caso de exception
            $this->call($valorcontrolleraction[0], $valorcontrolleraction[1]);
        }
    }

    //cargo las rutas (siempre van a estar hardcodeadas)
    //Cada tarea agrega sus rutas SOLO dentro de su bloque: así los PRs no chocan.
    public function cargar_rutas(){
        // ---------- Base (Fase 0) ----------
        $this->register('POST@/registrarse', 'RegistroController@registrar');
        $this->register('POST@/reenviar-registro', 'RegistroController@reenviar');//sin sesión: la cuenta todavía no existe
        $this->register('POST@/iniciar-sesion', 'InicioSesionController@iniciaSesion');
        $this->register('POST@/cerrar-sesion', 'InicioSesionController@cierraSesion');
        $this->register('GET@/sesion', 'InicioSesionController@dameSesion');
        // ---------- fin Base ----------

        // ---------- Recuperación de contraseña ----------
        $this->register('POST@/recuperar-contrasenia', 'RecuperacionContraseniaController@solicitar');
        $this->register('POST@/restablecer-contrasenia', 'RecuperacionContraseniaController@restablecer');
        // ---------- fin Recuperación de contraseña ----------

        // ---------- Tarea 1: cuentas y roles ----------
        $this->register('POST@/hacerse-propietario', 'PropietarioController@hacerse');
        $this->register('GET@/datos-fiscales', 'PropietarioController@datosFiscales');
        $this->register('POST@/datos-fiscales/billetera', 'PropietarioController@billetera');
        // ---------- fin Tarea 1 ----------

        // ---------- Tarea 2: verificación de mail y backoffice ----------
        $this->register('POST@/verificar-mail', 'VerificacionMailController@verificar');
        $this->register('POST@/reenviar-verificacion', 'VerificacionMailController@reenviar');
        $this->register('GET@/backoffice/usuarios', 'BackofficeController@listar');
        $this->register('GET@/backoffice/usuario', 'BackofficeController@detalle');
        $this->register('POST@/backoffice/usuario/estado', 'BackofficeController@cambiarEstado');
        $this->register('GET@/backoffice/liquidaciones', 'LiquidacionesController@todas');
        $this->register('GET@/backoffice/estado-sistema', 'EstadoSistemaController@estado');//observabilidad: API, base, crons y pendientes
        $this->register('GET@/backoffice/actividad', 'ActividadController@listar');//el registro de eventos (pantalla Actividad)
        //la campanita: las notificaciones del usuario logueado (cualquier rol)
        $this->register('GET@/notificaciones', 'NotificacionesController@listar');
        $this->register('GET@/notificaciones/sin-leer', 'NotificacionesController@contarSinLeer');
        $this->register('POST@/notificaciones/leer', 'NotificacionesController@leer');
        // ---------- fin Tarea 2 ----------

        // ---------- Tarea 3: sesiones escalables ----------
        $this->register('GET@/estado', 'EstadoController@estado');
        $this->register('GET@/metricas', 'MetricasController@metricas');//para Prometheus / Grafana Cloud, con token
        // ---------- fin Tarea 3 ----------

        // ---------- Tarea 4: OAuth ----------
        $this->register('GET@/oauth/google', 'OAuthController@iniciarGoogle');
        $this->register('GET@/oauth/google/callback', 'OAuthController@callbackGoogle');
        $this->register('POST@/completar-datos', 'OAuthController@completarDatos');
        // ---------- fin Tarea 4 ----------

        // ---------- Épicas 2 y 3: base de las unidades ----------
        $this->register('GET@/localidades', 'LocalidadesController@listar');
        $this->register('GET@/unidades/resumen', 'ResumenUnidadController@resumen');
        // ---------- fin base de las unidades ----------

        // ---------- PR 2: alta y datos de la unidad (US2.1, US2.6) ----------
        $this->register('POST@/unidades/crear', 'UnidadesController@crear');
        $this->register('GET@/unidades/mias', 'UnidadesController@mias');
        $this->register('GET@/unidades/datos', 'UnidadesController@datos');
        $this->register('POST@/unidades/editar', 'UnidadesController@editar');
        $this->register('POST@/unidades/deposito', 'UnidadesController@deposito');
        $this->register('POST@/unidades/fotos/firma', 'FotosUnidadController@firma');
        $this->register('POST@/unidades/fotos/agregar', 'FotosUnidadController@agregar');
        $this->register('POST@/unidades/fotos/quitar', 'FotosUnidadController@quitar');
        $this->register('POST@/unidades/fotos/principal', 'FotosUnidadController@principal');
        $this->register('POST@/unidades/fotos/mover', 'FotosUnidadController@mover');
        // ---------- fin PR 2 ----------

        // ---------- PR 3: condiciones comerciales (US2.7, US2.8, US2.9) ----------
        $this->register('GET@/unidades/temporadas', 'TemporadasController@listar');
        $this->register('POST@/unidades/temporadas/crear', 'TemporadasController@crear');
        $this->register('POST@/unidades/temporadas/editar', 'TemporadasController@editar');
        $this->register('POST@/unidades/temporadas/borrar', 'TemporadasController@borrar');
        $this->register('GET@/unidades/precios', 'PreciosController@ver');
        $this->register('POST@/unidades/precios/cargar', 'PreciosController@cargar');
        $this->register('GET@/unidades/politica', 'PoliticaController@ver');
        $this->register('POST@/unidades/politica', 'PoliticaController@guardar');
        // ---------- fin PR 3 ----------

        // ---------- PR 4: publicación y bloqueos (US3.1, US3.3) ----------
        $this->register('POST@/unidades/publicar', 'PublicacionController@publicar');
        $this->register('POST@/unidades/pausar', 'PublicacionController@pausar');
        $this->register('GET@/unidades/bloqueos', 'BloqueosController@listar');
        $this->register('POST@/unidades/bloqueos/crear', 'BloqueosController@crear');
        $this->register('POST@/unidades/bloqueos/liberar', 'BloqueosController@liberar');
        // ---------- fin PR 4 ----------

        // ---------- PR 5: búsqueda y detalle (US3.2) ----------
        $this->register('GET@/buscar', 'BusquedaController@buscar');
        $this->register('GET@/alojamiento', 'AlojamientoController@detalle');
        $this->register('GET@/alojamiento/calendario', 'AlojamientoController@calendario');
        // ---------- fin PR 5 ----------

        // ---------- PR 6: gestión de la unidad (US2.2, US2.3, US2.4, US2.5) ----------
        $this->register('GET@/unidades/gestion', 'GestionUnidadController@ver');
        $this->register('POST@/unidades/administrador/asignar', 'GestionUnidadController@asignarAdministrador');
        $this->register('POST@/unidades/administrador/comision', 'GestionUnidadController@cambiarComision');
        $this->register('POST@/unidades/administrador/quitar', 'GestionUnidadController@quitarAdministrador');
        $this->register('POST@/unidades/operador/asignar', 'GestionUnidadController@asignarOperador');
        $this->register('POST@/unidades/operador/quitar', 'GestionUnidadController@quitarOperador');
        $this->register('GET@/administrador/unidades', 'CarteraAdministradorController@listar');
        //unidades grupales (US4.4): las arma el administrador; el huésped las encuentra en /buscar
        $this->register('GET@/administrador/grupales', 'UnidadesGrupalesController@listar');
        $this->register('POST@/administrador/grupales/crear', 'UnidadesGrupalesController@crear');
        $this->register('POST@/administrador/grupales/editar', 'UnidadesGrupalesController@editar');
        $this->register('POST@/administrador/grupales/estado', 'UnidadesGrupalesController@cambiarEstado');
        $this->register('GET@/grupal', 'UnidadesGrupalesController@detalle');
        $this->register('POST@/reservas/grupal/crear', 'ReservasGrupalesController@crear');//reserva grupal (US4.4)
        $this->register('GET@/pagos/grupo/sena', 'ReservasGrupalesController@sena');
        $this->register('GET@/pagos/grupo/saldo', 'ReservasGrupalesController@saldo');
        $this->register('POST@/pagos/grupo/confirmar', 'ReservasGrupalesController@confirmar');
        // ---------- fin PR 6 ----------

        // ---------- Épica 4: reservas (entrega 4, sin pagos) ----------
        $this->register('POST@/reservas/crear', 'ReservasController@crear');
        $this->register('GET@/reservas/mias', 'ReservasController@mias');
        $this->register('POST@/reservas/cancelar', 'ReservasController@cancelar');
        $this->register('GET@/reservas/cancelacion', 'ReservasController@cancelacion');//Rol 2: cuánto se devuelve si cancela
        $this->register('GET@/unidades/reservas', 'ReservasController@deLaUnidad');
        $this->register('POST@/unidades/reservas/cancelar', 'CancelacionPropietarioController@cancelar');//cancela el propietario (#63)
        $this->register('GET@/unidades/reservas/excepcion', 'CancelacionPropietarioController@verExcepcion');//excepción (#64, L2-19)
        $this->register('POST@/unidades/reservas/excepcion', 'CancelacionPropietarioController@darExcepcion');
        $this->register('POST@/unidades/reservas/excepcion/renunciar', 'CancelacionPropietarioController@renunciarExcepcion');//no devolver nada
        $this->register('GET@/operador/agenda', 'AgendaOperadorController@ver');
        $this->register('POST@/operador/estadias/registrar', 'EstadiasController@registrar');
        $this->register('GET@/reservas/huespedes', 'HuespedesReservaController@ver');
        $this->register('POST@/reservas/huespedes', 'HuespedesReservaController@guardar');
        $this->register('GET@/reservas/huespedes/exportar', 'HuespedesReservaController@exportar');
        $this->register('GET@/unidades/libro', 'HuespedesReservaController@deLaUnidad');
        // ---------- fin Épica 4 ----------


        // ---------- Liquidaciones (entrega del 80 %, Rol 4) ----------
        $this->register('GET@/liquidaciones/mias', 'LiquidacionesController@mias');
        $this->register('GET@/liquidaciones/comprobante', 'LiquidacionesController@comprobante');
        $this->register('GET@/administrador/comisiones', 'LiquidacionesController@comisiones');
        $this->register('POST@/liquidaciones/generar', 'LiquidacionesController@generar');
        $this->register('POST@/liquidaciones/pagar', 'LiquidacionesController@pagar');
        // ---------- fin Liquidaciones ----------
        // ---------- Pagos (L2-28, L2-30: seña; L2-6, RF-26: saldo) ----------
        $this->register('GET@/pagos/sena', 'PagosController@sena');
        $this->register('GET@/pagos/saldo', 'PagosController@saldo');
        $this->register('POST@/pagos/confirmar', 'PagosController@confirmar');
        // ---------- fin Pagos ----------

        // ---------- La 25, entrega del 14/11 (decisiones #67 a #72) ----------
        $this->register('GET@/unidades/descuentos', 'DescuentosController@ver');//rama descuentos (US2.10)
        $this->register('POST@/unidades/descuentos', 'DescuentosController@guardar');
        $this->register('GET@/reservas/extension', 'ExtensionesController@cotizar');//rama extension-back (US7.1)
        $this->register('POST@/reservas/extender', 'ExtensionesController@extender');
        $this->register('GET@/reservas/cambio-fechas', 'CambiosDeFechaController@cotizar');//modificar fechas (RF-27)
        $this->register('POST@/reservas/cambio-fechas', 'CambiosDeFechaController@confirmar');
        // ---------- fin La 25 ----------

        // ---------- Entrega final del 28/11: estadísticas (RF-12) ----------
        $this->register('GET@/unidades/estadisticas', 'EstadisticasController@ver');
        // ---------- fin estadísticas ----------

        // ---------- Entrega final del 28/11: sincronizar con Booking y Airbnb (US3.5, RF-16) ----------
        $this->register('GET@/unidades/calendarios', 'CalendariosController@listar');
        $this->register('POST@/unidades/calendarios/agregar', 'CalendariosController@agregar');
        $this->register('POST@/unidades/calendarios/borrar', 'CalendariosController@borrar');
        $this->register('POST@/unidades/calendarios/sincronizar', 'CalendariosController@sincronizar');
        $this->register('POST@/unidades/calendarios/enlace', 'CalendariosController@crearEnlace');//el enlace iCal propio
        $this->register('GET@/calendario.ics', 'CalendariosController@publicar');//público: lo leen Booking y Airbnb
        // ---------- fin calendarios externos ----------
    }
    //Registra las rutas en el ROUTER
    public function register($method_http_y_path, $controller_y_action){
        $this->routes[$method_http_y_path] = $controller_y_action;
    }
}
