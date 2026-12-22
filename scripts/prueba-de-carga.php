<?php

//Prueba de carga: simula varios usuarios buscando alojamiento al mismo tiempo y mide cuánto tarda cada pedido.
//Sirve para ver en Grafana cómo sube la latencia con la concurrencia y si cruza el umbral de la alerta.
//Solo hace búsquedas (GET /buscar): no crea reservas ni toca datos. Se corre por consola, desde la raíz del back:
//
//    php scripts/prueba-de-carga.php --url=https://<back>/buscar --usuarios=20 --pedidos=10
//
//  --usuarios  cuántos usuarios a la vez (pedidos en vuelo al mismo tiempo). Por defecto 10
//  --pedidos   cuántas búsquedas hace cada usuario. Por defecto 10
//  --url       a dónde (por defecto, el back local de desarrollo)
//Al final muestra: pedidos, errores, pedidos por segundo y los tiempos (mediana, p95 y máximo).
//Cuenta como error todo lo que no sea 200. A diferencia de la prueba con k6 (tests/carga), no necesita Docker y usa
//la búsqueda, que es lo que más hace un huésped. La carpeta scripts/ está fuera de index/: el servidor web no la expone.

if (php_sapi_name() !== 'cli') {
    exit(1);
}

//Lee --nombre=valor de la línea de comandos
$opciones = getopt('', ['url:', 'usuarios:', 'pedidos:']);
$url = $opciones['url'] ?? 'http://localhost:8000/buscar';
$usuarios = max(1, (int) ($opciones['usuarios'] ?? 10));
$total = $usuarios * max(1, (int) ($opciones['pedidos'] ?? 10));

//Una búsqueda válida: dentro de 30 días, 3 noches, 2 personas
$busqueda = $url . '?' . http_build_query([
    'ingreso'  => (new DateTimeImmutable('+30 days'))->format('Y-m-d'),
    'egreso'   => (new DateTimeImmutable('+33 days'))->format('Y-m-d'),
    'personas' => 2,
]);

//Un pedido nuevo, listo para sumar al grupo de pedidos en paralelo
$nuevo = function () use ($busqueda) {
    $curl = curl_init($busqueda);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    return $curl;
};

echo "Prueba de carga: $usuarios usuarios a la vez, $total búsquedas en total\n$busqueda\n\n";
$multi = curl_multi_init();
$tiempos = [];
$errores = 0;
$enviados = 0;
$inicio = microtime(true);

//Arranca con un pedido por usuario; cada vez que uno termina, ese usuario manda el siguiente
for (; $enviados < min($usuarios, $total); $enviados++) {
    curl_multi_add_handle($multi, $nuevo());
}
do {
    curl_multi_exec($multi, $activos);
    curl_multi_select($multi, 1.0);
    while ($terminado = curl_multi_info_read($multi)) {
        $curl = $terminado['handle'];
        $tiempos[] = curl_getinfo($curl, CURLINFO_TOTAL_TIME);
        if ($terminado['result'] !== CURLE_OK || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            $errores++;
        }
        curl_multi_remove_handle($multi, $curl);
        if ($enviados < $total) {
            curl_multi_add_handle($multi, $nuevo());
            $enviados++;
            $activos = 1;
        }
    }
} while ($activos > 0);
$duracion = microtime(true) - $inicio;

//El percentil $p (0 a 100) de una lista ordenada
$percentil = fn (array $ordenados, float $p): float => $ordenados[(int) max(0, ceil($p / 100 * count($ordenados)) - 1)];
sort($tiempos);
printf("Pedidos:            %d (%d con error)\n", count($tiempos), $errores);
printf("Duración total:     %.1f s (%.1f pedidos por segundo)\n", $duracion, count($tiempos) / $duracion);
printf("Mediana (p50):      %d ms\n", $percentil($tiempos, 50) * 1000);
printf("p95:                %d ms\n", $percentil($tiempos, 95) * 1000);
printf("Máximo:             %d ms\n", end($tiempos) * 1000);
exit($errores > 0 ? 1 : 0);
