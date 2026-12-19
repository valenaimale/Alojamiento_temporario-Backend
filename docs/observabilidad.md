# Observabilidad y monitoreo

**En resumen:** para saber si HayLugar anda bien, y qué pasó cuando algo falla, hay cinco piezas. Cada una contesta una pregunta distinta:

| Pregunta | Dónde se mira | Quién lo escribe |
|---|---|---|
| ¿La API está viva ahora? | `GET /estado` y el **monitor** de GitHub Actions (programado cada 15 minutos, avisa por mail si la encuentra caída) | El back / GitHub |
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

## Qué hacer si…

| Pasa esto | Mirar | Qué hacer |
|---|---|---|
| Llega el mail del monitor | `/estado` y los logs de Railway | Si la base da error, revisar Aiven. Si Railway no responde, ver *Deployments* y, si fue un despliegue, hacer *Redeploy* del anterior |
| Un grupo de tareas figura **atrasado** | Railway → el servicio del cron → *Cron Runs* | Que el servicio exista, tenga el *Cron Schedule* y las variables |
| Una tarea figura con **error** | El detalle de la falla en Estado del sistema; después los logs con su hora | Corregir y esperar la próxima corrida (o correrla a mano) |
| Muchos **inicios de sesión fallidos** | Actividad, filtrando por ese tipo | Ver si es un usuario o un ataque; bloquear la cuenta desde el backoffice si hace falta |
| El backup sale en rojo | Actions → Backup de la base | Ver el paso que falló; mientras tanto queda el backup automático de Aiven |
