<?php

namespace App\Controllers;

use App\Request\Respuesta;
use App\Validacion\Metricas;

//GET /metricas: las métricas para Prometheus (las lee Grafana Cloud cada minuto, docs/observabilidad.md).
//Pide el token de METRICAS_TOKEN en el header "Authorization: Bearer <token>": son números, pero no son para
//cualquiera. Sin METRICAS_TOKEN configurado, la ruta no existe (404).
class MetricasController
{
    //Devuelve las métricas en el formato de texto de Prometheus, si el token es el correcto
    public function metricas()
    {
        $token = getenv('METRICAS_TOKEN') ?: '';
        if ($token === '') {
            return Respuesta::error('Ruta no encontrada', 404);
        }
        $enviado = preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (!hash_equals($token, (string) $enviado)) {//hash_equals: compara en tiempo constante
            return Respuesta::error('Token inválido', 401);
        }
        header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
        echo Metricas::texto();
    }
}
