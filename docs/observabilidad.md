# Observabilidad y monitoreo

**En resumen:** para saber si HayLugar anda bien, y qué pasó cuando algo falla, hay seis piezas. Cada una contesta una pregunta distinta:

| Pregunta | Dónde se mira | Quién lo escribe |
|---|---|---|
| ¿La API está viva ahora? | `GET /estado` y el **monitor** de GitHub Actions (programado cada 15 minutos, avisa por mail si la encuentra caída) | El back / GitHub |
| ¿Cómo viene andando, y quién avisa si algo se pasa de un límite? | **Grafana Cloud**: el panel HayLugar y 12 alertas por mail (sección 6) | `GET /metricas` y las sondas de Grafana |
| ¿Qué falló en esta petición, técnicamente? | **Logs** JSON en Railway, buscando por `request_id` | `App\Log\Log` |
| ¿Quién hizo qué y cuándo, en el negocio? | Pantalla **Actividad** del backoffice | `App\Log\Evento` ([api/actividad.md](api/actividad.md)) |
| ¿Corren los crons? ¿Fallaron? ¿Por qué? | Pantalla **Estado del sistema** del backoffice | `App\Validacion\CorridaDeTareas` |
| ¿Hay backup? ¿Se puede restaurar? | **Estado del sistema** (las últimas ejecuciones) y GitHub Actions | `backup-bd.yml`, `restaurar-bd.yml` ([backups.md](backups.md)) |

## 1. Health check: `GET /estado`

Responde **200** si el back y la base responden, y **503** si no. Trae la versión desplegada (el commit) y la réplica que contestó. Lo usan Railway (antes de pasarle tráfico a una versión nueva), el monitor y la pantalla Estado del sistema. Es público, rápido y no muestra datos.

## 2. Monitor externo (uptime)

El workflow [`.github/workflows/monitor.yml`](../.github/workflows/monitor.yml) consulta `/estado` **desde afuera**, programado cada 15 minutos (los servidores de GitHub, no Railway): así se detecta también si se cae Railway entero.

- Si no responde 200 con `"estado":"ok"`, espera 30 segundos y prueba otra vez (para no avisar por un corte de un segundo).
- Si sigue mal, la ejecución **falla y GitHub manda un mail** a quien tiene notificaciones de Actions.
- Cada ejecución deja en su resumen la URL, el código HTTP y cuánto tardó. La pantalla Estado del sistema calcula con esas ejecuciones el **% de disponibilidad**.
- La URL se puede cambiar con la variable del repo `URL_ESTADO` (Settings → Secrets and variables → Actions → Variables). Si no está, usa la del back de Railway.

> **GitHub no garantiza los horarios.** Está programado cada 15 minutos, pero saltea muchas ejecuciones: medido el 19/12/2026, la mitad salió más de 6 horas después de la anterior. Sirve para tener un historial desde afuera, no para enterarse de una caída en el momento.

## 3. Logs técnicos

Cada línea es un JSON con `time`, `level`, `message`, `request_id` y, si hubo, la excepción. Van a stderr y los junta Railway (**Deployments → View logs**), donde se filtran, por ejemplo, con `@level:error` o `@request_id:<id>`.

Cada respuesta trae el header **`X-Request-Id`**: si alguien reporta un error, con ese id se encuentran todas las líneas de su petición. Los eventos del negocio guardan el mismo `request_id`, así que desde la pantalla Actividad se puede saltar a los logs.

## 4. Tareas programadas (crons)

Railway corre `scripts/tareas-programadas.php` en dos servicios con cron: **frecuentes** (cada 10 minutos) y **diarias** (a las 6 de Argentina). Cada tarea corre en su propio proceso y, si una falla, las demás corren igual.

**Cada corrida queda anotada** en la tabla `corridas_de_tareas` (`App\Validacion\CorridaDeTareas`):

| Columna | Qué guarda |
|---|---|
| `corrida` | Un id que agrupa las tareas de la misma ejecución del cron |
| `grupo`, `tarea` | `frecuentes`/`diarias` y el script |
| `empezo_en`, `termino_en`, `duracion_ms` | Cuándo y cuánto tardó (UTC). Sin `termino_en` = todavía corriendo, o se cortó |
| `codigo` | El código de salida: 0 = bien |
| `salida` | Los últimos 4000 caracteres de lo que imprimió (ahí está el resultado o el error) |

Lo que imprime cada tarea **sigue saliendo en los logs de Railway** como antes. Si la base no responde, las tareas corren igual y solo no quedan anotadas. Las corridas se guardan **30 días** (las borra la tarea diaria `borrar-registros-vencidos.php`).

## 5. Pantalla "Estado del sistema" (backoffice)

`GET /backoffice/estado-sistema` (solo el backoffice: sin sesión 401, otro rol 403). Devuelve:

| Parte | Qué trae |
|---|---|
| `api` | Versión (commit), réplica que respondió, driver de sesiones, versión de PHP |
| `base_de_datos` | `estado` y `latencia_ms` (cuánto tardó un `SELECT 1`) |
| `tareas` | Por grupo: última corrida, hace cuántos minutos, **`atrasado`** (frecuentes: más de 25 min sin correr; diarias: más de 26 h), cada tarea con su resultado (`ok`, `error`, `corriendo`) y las **fallas de las últimas 24 h** con lo que imprimieron |
| `negocio` | Reservas esperando la seña, devoluciones pendientes, liquidaciones sin pagar, calendarios externos con error, eventos e inicios de sesión fallidos de las últimas 24 h |

La pantalla del front además:

- tiene un botón **"Probar réplicas"**, que llama varias veces a `/estado` y muestra qué réplicas contestaron (para ver el balanceo);
- muestra las últimas ejecuciones del **backup**, la **restauración** y el **monitor**, que lee de la API pública de GitHub desde el navegador (sin tokens: el repo es público). Se actualiza al entrar y cada 5 minutos, para no pasar el límite de GitHub (60 consultas por hora).

No muestra datos personales ni secretos: solo estados, cantidades y la salida de los scripts.

## 6. Métricas y alertas (Grafana Cloud)

El back expone sus números en **`GET /metricas`**, en el formato de Prometheus. **Grafana Cloud** los lee cada minuto, los guarda, los dibuja en el panel **HayLugar** y manda un mail si alguno cruza un umbral. Además chequea `/estado` desde afuera cada minuto, con sondas en otros países.

```
Usuarios ──► Railway: back (2 réplicas) ──► MySQL (Aiven)
                  │ cada pedido suma sus contadores en Redis
                  ▼ GET /metricas, con token, cada minuto
Grafana Cloud: Prometheus guarda ──► panel + 12 alertas ──► mail
                  ▲
Sondas de Grafana: GET /estado, cada minuto
```

**Por qué Grafana Cloud y no Prometheus en Railway:** el que vigila tiene que estar afuera de lo que vigila. Si el monitoreo viviera en Railway, al caerse Railway se caería también y nadie se enteraría.

`/metricas` pide el token de `METRICAS_TOKEN` (`Authorization: Bearer`): sin él responde 401, y si la variable no está configurada la ruta no existe (404). Solo devuelve números, ningún dato personal.

### Qué se mide

| Métrica | Señal | Qué dice |
|---|---|---|
| `haylugar_http_pedidos_total{ruta, codigo}` | Tráfico y errores | Pedidos atendidos, por ruta y código HTTP |
| `haylugar_http_duracion_segundos` (histograma) | Latencia | Cuánto tardó el back en procesar cada pedido |
| `probe_http_total_duration_seconds` | Latencia | Lo que tarda `/estado` visto desde afuera, con la cola incluida (lo mide Grafana) |
| `probe_success` | Disponibilidad | 1 si las sondas pudieron abrir `/estado` y decía "ok" (lo mide Grafana) |
| `haylugar_base_de_datos_arriba` | Disponibilidad | 1 si MySQL responde |
| `haylugar_base_de_datos_bytes{parte}`, `..._capacidad_bytes` | Saturación | Disco usado (tablas y binlogs) contra el del plan (`DB_CAPACIDAD_GB`) |
| `haylugar_base_de_datos_conexiones`, `..._maximas` | Saturación | Conexiones abiertas a MySQL contra el máximo |
| `haylugar_replica_memoria_bytes`, `..._limite_bytes` | Saturación | Memoria de la réplica que contestó |
| `haylugar_reservas{estado}`, `haylugar_reservas_creadas_24h` | Negocio | Reservas por estado y creadas en las últimas 24 horas |
| `haylugar_pagos_fallidos_24h`, `haylugar_liquidaciones_pendientes` | Negocio | Pagos que fallaron y liquidaciones sin pagar |
| `haylugar_devoluciones_pendientes`, `haylugar_devolucion_mas_vieja_segundos` | Negocio | Devoluciones sin confirmar y hace cuánto espera la más vieja |
| `haylugar_cron_segundos_desde_ultima_corrida{grupo}`, `haylugar_cron_tareas_fallidas_1h{grupo}` | Operación | Si corren los crons y cuántas tareas fallaron |
| `haylugar_backup_segundos_desde_ultimo_ok` | Operación | Hace cuánto salió bien el último backup |

Dos decisiones:

- **Los contadores van a Redis**, el mismo de las sesiones. Con dos réplicas, si cada una contara en su memoria, Grafana vería solo la parte de la que le contestó.
- **Una ruta que no existe se cuenta como `otra`.** Cada ruta distinta crea una serie nueva: un robot que prueba mil direcciones inventadas crearía mil series.

### Las alertas

Llegan por mail. Las dos primeras avisan también si dejan de llegar datos.

| Alerta | Severidad | Se dispara con | Por qué |
|---|---|---|---|
| La app no responde desde afuera | Crítica | Menor que 0,5 durante 2 min | Las sondas de Grafana no pueden abrir /estado: la app está caída para los usuarios (Railway, la base o Redis). |
| La base no responde o no llegan las métricas | Crítica | Menor que 1 durante 2 min | El back no se puede conectar a MySQL, o Grafana no puede leer /metricas. |
| Disco de la base por encima del 80 % | Crítica | Mayor que 80 durante 15 min | Con el disco lleno MySQL deja de escribir: no se pueden crear reservas ni anotar pagos. |
| Muchos errores 5xx | Crítica | Mayor que 5 durante 5 min | Más del 5 % de los pedidos falla del lado del servidor (con más de 30 pedidos en 5 minutos). |
| El cron de tareas frecuentes no corre | Crítica | Mayor que 1800 durante 1 min | Hace más de 30 minutos que no corre: no se marcan expiradas ni no-shows, no salen devoluciones ni liquidaciones, no se piden backups. |
| Una devolución al huésped está trabada | Crítica | Mayor que 1800 durante 1 min | Una devolución lleva más de 30 minutos sin confirmarse en la red: es plata de un huésped. |
| No hay backup reciente | Crítica | Mayor que 10800 durante 5 min | El último backup bueno tiene más de 3 horas (el objetivo es 1 hora). Si se pierde la base, se perdería más que eso. |
| La app está lenta para el usuario | Advertencia | Mayor que 2 durante 5 min | Abrir /estado desde afuera tarda más de 2 s. Incluye la cola: es lo que siente el usuario cuando hay muchos a la vez. |
| El back tarda en procesar | Advertencia | Mayor que 1 durante 10 min | El 5 % más lento de los pedidos tarda más de 1 s en el back (consultas lentas, la red de la blockchain). |
| Conexiones a MySQL por encima del 80 % | Advertencia | Mayor que 80 durante 5 min | Si se llenan, los pedidos nuevos no se pueden conectar a la base. |
| Memoria de una réplica por encima del 90 % | Advertencia | Mayor que 90 durante 10 min | El contenedor está por quedarse sin memoria y Railway lo reiniciaría. |
| Varios pagos fallidos | Advertencia | Mayor que 3 durante 1 min | Más de 3 pagos fallidos en 24 h: puede haber un problema con la red o con MetaMask. |

La memoria de Aiven cerca del 80 % **es normal** (MySQL la usa como caché) y por eso no tiene alerta.

El panel y las alertas están versionados en [`docs/grafana/`](grafana/README.md), con los pasos para instalarlos desde cero.

### Prueba de carga

`scripts/prueba-de-carga.php` simula varios usuarios buscando alojamiento a la vez (solo `GET /buscar`: no toca datos). Mientras corre, en el panel se ven subir el tráfico y la latencia. La prueba formal del RNF-13 es la de k6 ([tests/carga](../tests/carga/README.md)).

## Qué hacer si…

| Pasa esto | Mirar | Qué hacer |
|---|---|---|
| Llega un mail de Grafana | El panel HayLugar: qué señal se movió y desde cuándo | El mail dice qué significa la alerta; seguir por la fila que corresponda de esta tabla |
| Llega el mail del monitor | `/estado` y los logs de Railway | Si la base da error, revisar Aiven. Si Railway no responde, ver *Deployments* y, si fue un despliegue, hacer *Redeploy* del anterior |
| Un grupo de tareas figura **atrasado** | Railway → el servicio del cron → *Cron Runs* | Que el servicio exista, tenga el *Cron Schedule* y las variables |
| Una tarea figura con **error** | El detalle de la falla en Estado del sistema; después los logs con su hora | Corregir y esperar la próxima corrida (o correrla a mano) |
| Muchos **inicios de sesión fallidos** | Actividad, filtrando por ese tipo | Ver si es un usuario o un ataque; bloquear la cuenta desde el backoffice si hace falta |
| El backup sale en rojo | Actions → Backup de la base | Ver el paso que falló; mientras tanto queda el backup automático de Aiven |
