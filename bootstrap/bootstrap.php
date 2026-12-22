<?php
//En este archivo se carga toda la configuracion de la aplicacion.


require __DIR__ . '/../vendor/autoload.php';
//autoload.php carga de forma automatica todas las
//clases declaradas en el composer, evitando tener que hacer
//un require __DIR__ . '/../router/Router.php' distinto
//(ya que es relativo a la carpeta donde estes parado)
//por cada vez que se quiera usar el router en un archivo
//con autoload, todos los archivos usan "use App\Router\Router;"
//para utilizar el router, sin importar en que carpeta esten parados.
//esto es gracias a que el autoload mapea todos los 
//namespaces con su respectiva ruta (este mapeo esta especificado
//en composer.json), es decir, ya hace el 
// 'require __DIR__ ....' de cada clase especificada 
//en el composer.json internamente. El 'require __DIR__ . '/../vendor/autoload.php';'
//se hace solo una vez en el bootstrap y luego las clases/scripts
//php van a poder utilizar los namespaces que aparecen en composer.json
//mediante el use.

use App\Router\Router;
use App\Request\Request;
use App\Config\Config;
use App\Sesion\ManejadorSesionRedis;
use App\Log\Log;

//---------- ERRORES Y LOGS ----------
ini_set('display_errors', '0');//ningún error de PHP se muestra en la respuesta: al usuario solo le llega el JSON
ini_set('log_errors', '1');//los avisos de PHP (warnings) quedan en el log del servidor
ini_set('zend.exception_ignore_args', '1');//los stack traces del log no incluyen los valores de los argumentos (pueden ser datos sensibles)
header_remove('X-Powered-By');//no se informa la versión de PHP: sería una pista gratis para un atacante
header('X-Request-Id: ' . Log::idPeticion());//el mismo identificador que va en las líneas de log de esta petición
//---------- fin ERRORES Y LOGS ----------

//---------- MÉTRICAS ----------
//Al terminar cada pedido se anota su ruta, su código y cuánto tardó (App\Validacion\MedicionHttp), para /metricas.
//Va en una función de cierre (shutdown) para medir también los pedidos que terminan antes de llegar al router.
$inicioDelPedido = microtime(true);
register_shutdown_function(function () use ($inicioDelPedido) {
    global $router, $request;
    $ruta = isset($router, $request) && $router->existe($request->route()) ? $request->route() : 'otra';
    \App\Validacion\MedicionHttp::anotar($ruta, http_response_code() ?: 200, microtime(true) - $inicioDelPedido);
});
//---------- fin MÉTRICAS ----------

//---------- CORS ----------
//El front corre en otro origen (otro puerto), asi que el navegador bloquea
//sus peticiones salvo que el back lo autorice con estos headers.
//Live Server puede abrir el front como localhost o como 127.0.0.1: son origenes distintos.
//En produccion se suma la URL real del front (app.url_front, o la variable de entorno APP_URL_FRONT).
//(Con el rewrite de Vercel, el navegador ve front y back como el mismo sitio y CORS ni se usa,
//pero queda habilitado por si se llama al back directamente.)
$origenesPermitidos = ['http://localhost:5500', 'http://127.0.0.1:5500', rtrim(Config::obtener('app.url_front'), '/')];
$origen = $_SERVER['HTTP_ORIGIN'] ?? '';//se obtiene desde que pagina se hizo la peticion, 
//este es un dato que agrega el navegador

//se le esta diciendo al navegador (en desarrollo): "estos son los origenes 
//desde los cuales podes leer la response con JS", esto es necesario ya que
//el navegador bloquea por defecto la lectura de una peticion con JS desde otro 
//origen
//Origen-> protocolo+dominio+puerto 
//Sitio-> protocolo+dominio (sin puerto), esto es lo que se usa 
//para las cookies (samesite==lax, desde el mismo sitio se pueden enviar nomas).

//en produccion, el navegador ignora el header de ""Access-Control-Allow-Origin:"
//ya que para él, la peticion se envio al mismo sitio desde donde esta parado 
//(Página:    https://tu-app.vercel.app
//Petición:  https://tu-app.vercel.app/api/iniciar-sesion
//           → mismo origen. Este fetch no necesita CORS.)
if (in_array($origen, $origenesPermitidos, true)) {//compara si el origen obtenido arriba
//tiene permitido leer las respuestas que envia el back.
    header("Access-Control-Allow-Origin: $origen");//origen autorizado a leer las respuestas
    header('Vary: Origin');//la respuesta depende del origen que la pidio
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');//metodos permitidos
header('Access-Control-Allow-Headers: Content-Type');//headers que el front puede enviar
header('Access-Control-Allow-Credentials: true');//para que la cookie pueda viajar entre el front y el back

//Antes de un POST con JSON, el navegador manda una peticion OPTIONS (preflight)
//para preguntar si tiene permiso. Se responde con los headers de arriba y se corta aca.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {//esto en produccion nunca ocurre 
//ya que el navegador no envia nada directo al back, antes pasa por Vercel. Por lo
//que para el navegador siempre va a estar enviando una peticion desde el mismo 
//origen al que esta enviando la peticion: 
//(Página:    https://tu-app.vercel.app
//Petición:  https://tu-app.vercel.app/api/iniciar-sesion
//           → mismo origen. Este fetch no necesita CORS y no manda ningun OPTIONS.)

    http_response_code(204);
    exit;
}
//---------- fin CORS ----------

//Todas las respuestas del back son JSON.
header('Content-Type: application/json; charset=utf-8');
//Qué servidor atendió la petición: con varias réplicas detrás del balanceador, se ve en F12 → Network.
header('X-Replica: ' . gethostname());

//---------- SESIONES ----------
//Dónde se guardan: por defecto en archivos (como siempre). Con 'redis', todas las réplicas del backend
//comparten las sesiones, y se puede escalar horizontalmente (ver docs/escalado-horizontal.md).
//La variable de entorno SESIONES_DRIVER (la usa docker-compose) tiene prioridad sobre config/configuracion.php.
$driverSesiones = getenv('SESIONES_DRIVER') ?: Config::obtener('sesiones.driver');
if ($driverSesiones === 'redis') {
    $duracionSesion = (int) Config::obtener('sesiones.redis.duracion_segundos');
    //En producción (Railway), REDIS_URL trae todo junto, con la contraseña: redis://default:<clave>@<host>:<puerto>.
    //Sin REDIS_URL (docker-compose y desarrollo), host y puerto por separado, sin contraseña.
    $urlRedis = getenv('REDIS_URL') ?: '';
    $redis = new \Predis\Client($urlRedis !== '' ? $urlRedis : [
        'host' => getenv('REDIS_HOST') ?: Config::obtener('sesiones.redis.host'),
        'port' => (int) (getenv('REDIS_PORT') ?: Config::obtener('sesiones.redis.port')),
    ]);
    //a partir de acá PHP usa ManejadorSesionRedis para leer y escribir $_SESSION
    session_set_save_handler(
        new ManejadorSesionRedis($redis, Config::obtener('sesiones.redis.prefijo'), $duracionSesion),
        true
    );
    ini_set('session.gc_maxlifetime', (string) $duracionSesion);
}
ini_set('session.use_strict_mode', '1');//no acepta IDs de sesión inventados por el cliente
//crea uno nuevo

session_set_cookie_params([
    'httponly' => true,    //el JavaScript del front no puede leer la cookie (protege ante XSS)
    'samesite' => 'Lax',   //el navegador no manda la cookie en peticiones iniciadas desde otros sitios
    //en desarrollo es http, así que va false; en producción (https) se activa con SESIONES_COOKIE_SEGURA=1
    'secure'   => in_array((string) Config::obtener('sesiones.cookie_segura', '0'), ['1', 'true'], true),
]);
//Si Redis está caído, session_start() falla antes de llegar al router (que no lo puede atrapar):
//se responde un error JSON prolijo y el detalle queda en la terminal del servidor.
try {
    session_start();//recupera la sesión del usuario si trae la cookie, o crea una nueva
    //internamente lo que hace session_start() es buscar la cookie en los archivos
    //del servidor y una vez que obtiene los datos de sesion del usuario 
    //llena $_SESSION['usuario']=['id' => 7, 'rol' => 'huesped',
    // 'nombre' => 'Juan', 'mail_verificado' => true];
    //Que ocurre si el usuario no envio ninguna Cookie?
    //se crea una nueva Cookie (un nuevo id) y $_SESSION queda vacio
} catch (\Throwable $e) {
    Log::error('No se pudo iniciar la sesión', $e);
    \App\Request\Respuesta::error('Estamos con algunos inconvenientes. Vuelva a intentar en unos instantes...', 503);
    exit;
}
//---------- fin SESIONES ----------

$router = new Router();//este objeto va a redirigir la peticion al controlador que sepa resolverla

$request = new Request();//el objeto request va a tener los datos de la request.

$router->cargar_rutas();//aca se van a incializar todas las rutas posible
//de la aplicacion
$router->direct($request);//el router va a ejecutar el metodo correspondiente
//del controlador correspondiente que sepa resolver la request.