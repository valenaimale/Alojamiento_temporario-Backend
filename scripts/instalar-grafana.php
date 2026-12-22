<?php

//Carga en Grafana Cloud el panel y las 12 alertas de HayLugar, desde los archivos de docs/grafana/. Así el monitoreo
//queda versionado en el repo como el resto del sistema: si se pierde la cuenta de Grafana, se rearma con un comando.
//Se puede correr las veces que haga falta: lo que ya existe se actualiza, no se duplica.
//
//    GRAFANA_URL=https://<stack>.grafana.net GRAFANA_TOKEN=<token> php scripts/instalar-grafana.php --mail=alguien@mail.com
//
//  GRAFANA_TOKEN  el token de una "service account" de Grafana con rol Admin (docs/grafana/README.md). Es un secreto: no va al repo
//  --mail         a quién le llegan las alertas
//Antes tienen que existir, creados a mano en Grafana, el chequeo estado-haylugar y la conexión haylugar-back.
//La carpeta scripts/ está fuera de index/, así que el servidor web no la expone.

if (php_sapi_name() !== 'cli') {
    exit(1);
}

const CARPETA = 'haylugar';//el uid de la carpeta de Grafana donde quedan el panel y las alertas
const CONTACTO = 'HayLugar por mail';

$url = rtrim((string) getenv('GRAFANA_URL'), '/');
$token = (string) getenv('GRAFANA_TOKEN');
$mail = getopt('', ['mail:'])['mail'] ?? '';
if ($url === '' || $token === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Uso: GRAFANA_URL=... GRAFANA_TOKEN=... php scripts/instalar-grafana.php --mail=alguien@mail.com\n");
    exit(2);
}

//Le habla a la API de Grafana. Devuelve [código HTTP, respuesta]; corta todo si el código no es uno de los $esperados
$api = function (string $metodo, string $ruta, ?array $cuerpo = null, array $esperados = [200, 201, 202]) use ($url, $token): array {
    $curl = curl_init($url . $ruta);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
            'X-Disable-Provenance: true',//sin esto, las alertas no se podrían editar desde la pantalla de Grafana
        ],
    ]);
    if ($cuerpo !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $respuesta = curl_exec($curl);
    $codigo = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($respuesta === false || !in_array($codigo, $esperados, true)) {
        fwrite(STDERR, "Falló $metodo $ruta ($codigo): " . ($respuesta === false ? curl_error($curl) : $respuesta) . "\n");
        exit(1);
    }
    return [$codigo, json_decode($respuesta, true) ?? []];
};
//Lee un JSON de docs/grafana/
$leer = fn (string $archivo): array => json_decode((string) file_get_contents(__DIR__ . "/../docs/grafana/$archivo"), true, 512, JSON_THROW_ON_ERROR);

//1. El Prometheus del stack: en Grafana Cloud, el que termina en "-prom" (hay otros, de uso interno)
$prometheus = array_values(array_filter(
    $api('GET', '/api/datasources')[1],
    fn (array $d): bool => $d['type'] === 'prometheus' && str_ends_with($d['name'], '-prom')
));
if ($prometheus === []) {
    fwrite(STDERR, "No encontré el data source de Prometheus (el que termina en -prom)\n");
    exit(1);
}
$prometheus = $prometheus[0]['uid'];

//2. La carpeta (409 o 412: ya existía)
$api('POST', '/api/folders', ['uid' => CARPETA, 'title' => 'HayLugar'], [200, 409, 412]);

//3. El panel
$api('POST', '/api/dashboards/import', [
    'dashboard' => $leer('panel-haylugar.json'),
    'overwrite' => true,
    'folderUid' => CARPETA,
    'inputs'    => [['name' => 'DS_PROM', 'type' => 'datasource', 'pluginId' => 'prometheus', 'value' => $prometheus]],
]);
echo "Panel: listo\n";

//4. A quién avisar, y que las alertas de la carpeta vayan ahí
$contacto = ['name' => CONTACTO, 'type' => 'email', 'settings' => ['addresses' => $mail], 'disableResolveMessage' => false];
$existente = array_values(array_filter($api('GET', '/api/v1/provisioning/contact-points')[1], fn (array $c): bool => $c['name'] === CONTACTO));
$existente === []
    ? $api('POST', '/api/v1/provisioning/contact-points', $contacto)
    : $api('PUT', '/api/v1/provisioning/contact-points/' . $existente[0]['uid'], $contacto);
echo "Mail de las alertas: $mail\n";

//5. Las alertas. Cada una son dos pasos: A pide el número a Prometheus y C lo compara con el umbral
foreach ($leer('alertas.json') as $a) {
    $regla = [
        'uid'          => $a['uid'],
        'title'        => ($a['severidad'] === 'critica' ? '[Crítica] ' : '[Advertencia] ') . $a['titulo'],
        'ruleGroup'    => 'haylugar',
        'folderUID'    => CARPETA,
        'orgID'        => 1,
        'condition'    => 'C',
        'for'          => $a['pendiente'],
        'noDataState'  => $a['sin_datos'],
        'execErrState' => 'Error',
        'labels'       => ['severidad' => $a['severidad']],
        'annotations'  => ['summary' => $a['por_que']],
        'notification_settings' => ['receiver' => CONTACTO],
        'data'         => [
            [
                'refId' => 'A', 'datasourceUid' => $prometheus, 'relativeTimeRange' => ['from' => 600, 'to' => 0],
                'model' => ['refId' => 'A', 'expr' => $a['consulta'], 'instant' => true, 'range' => false, 'editorMode' => 'code'],
            ],
            [
                'refId' => 'C', 'datasourceUid' => '__expr__', 'relativeTimeRange' => ['from' => 0, 'to' => 0],
                'model' => [
                    'refId' => 'C', 'type' => 'threshold', 'expression' => 'A',
                    'datasource' => ['type' => '__expr__', 'uid' => '__expr__'],
                    'conditions' => [['evaluator' => ['type' => $a['condicion'] === 'mayor' ? 'gt' : 'lt', 'params' => [$a['umbral']]]]],
                ],
            ],
        ],
    ];
    [$codigo] = $api('GET', '/api/v1/provisioning/alert-rules/' . $a['uid'], null, [200, 404]);
    $codigo === 404
        ? $api('POST', '/api/v1/provisioning/alert-rules', $regla)
        : $api('PUT', '/api/v1/provisioning/alert-rules/' . $a['uid'], $regla);
    echo "Alerta: {$regla['title']}\n";
}
echo "Listo: $url/d/haylugar\n";
