# Grafana Cloud: panel y alertas

El panel **HayLugar** y sus 12 alertas, versionados en el repo. Qué mide cada métrica y por qué: [observabilidad.md, sección 6](../observabilidad.md#6-métricas-y-alertas-grafana-cloud).

| Archivo | Qué es |
|---|---|
| [`panel-haylugar.json`](panel-haylugar.json) | El panel, listo para importar |
| [`alertas.json`](alertas.json) | Las 12 alertas: consulta, umbral, cuánto tiene que durar y por qué existe |
| [`../../scripts/instalar-grafana.php`](../../scripts/instalar-grafana.php) | Carga las dos cosas en Grafana por su API |

## Instalarlo desde cero

**1. La cuenta.** En grafana.com, *Create free account* (no pide tarjeta), con un *stack* llamado `haylugar`.

**2. El chequeo externo.** *Testing & synthetics → Synthetics → Add new check → HTTP*:

| Campo | Valor |
|---|---|
| Job name | `estado-haylugar` (exacto: el panel y las alertas lo buscan así) |
| URL | `https://alojamientotemporario-backend-production.up.railway.app/estado` |
| Probe locations | 2: una de Sudamérica y una de Estados Unidos |
| Frequency | 1 minuto |
| Validación | Código 200 y que el cuerpo contenga `"estado":"ok"` |

**3. La conexión con `/metricas`.** *Connections → Add new connection → Metrics Endpoint*:

| Campo | Valor |
|---|---|
| Scrape job name | `haylugar-back` |
| URL | `https://alojamientotemporario-backend-production.up.railway.app/metricas` |
| Authentication | Bearer, con el valor de `METRICAS_TOKEN` de Railway |
| Scrape interval | 1 minuto |

**4. El panel y las alertas.** En *Administration → Users and access → Service accounts*, crear una con rol **Admin** y generarle un token. Después, desde la raíz del back:

```bash
GRAFANA_URL=https://haylugar.grafana.net GRAFANA_TOKEN=<token> php scripts/instalar-grafana.php --mail=<a quién avisar>
```

Se puede correr de nuevo cuando cambian los archivos: actualiza lo que existe, no lo duplica. Al terminar, borrar el token de la *service account*.

**A mano, sin el script:** el panel se importa en *Dashboards → New → Import* (pegar el JSON y elegir el data source que termina en `-prom`). Las alertas se cargan una por una en *Alerting → Alert rules*, con los datos de `alertas.json`.

> Ni el token de Grafana ni `METRICAS_TOKEN` van al repo, a un PR o a una captura.
