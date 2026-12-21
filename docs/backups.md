# Backups y restore

**En resumen:** la base de producción tiene **dos backups independientes**: el automático diario de Aiven y uno propio, **programado cada hora**, cifrado, que se guarda 30 días en GitHub. El backup propio **se restaura de prueba cada vez que se hace**: se sabe que sirve, no se supone. El código del back y del front está en GitHub, y Railway y Vercel guardan los despliegues anteriores para volver atrás con un clic.

**Restaurar desde el entorno desplegado** (sin la PC de nadie): GitHub → **Actions → Restaurar un backup → Run workflow** carga el último backup en una base nueva de Aiven y deja la comparación de filas en el resumen. Nunca pisa producción.

## Qué se respalda y dónde

| Qué | Backup | Dónde queda | Cuánto tiempo | Cómo se recupera |
|---|---|---|---|---|
| **Base de datos** (Aiven) | Automático de Aiven, todos los días | Fuera del servidor de la base: DigitalOcean, San Francisco (`do-sfo2`) | Unos días (depende del plan) | Desde la consola de Aiven ("Backups and forking") |
| **Base de datos** | **Propio**: dump cifrado, programado cada hora | GitHub Actions, como artifact de cada ejecución | **30 días** | Con `scripts/backup/restaurar-backup.sh` (abajo) |
| **Código del back y del front** | Cada commit | GitHub (y en la PC de cada integrante) | Todo el historial | `git clone` |
| **Back desplegado** (Railway) | Cada despliegue | Railway | Los despliegues anteriores | Railway → el servicio → *Deployments* → *Redeploy* en uno anterior |
| **Front desplegado** (Vercel) | Cada despliegue | Vercel | Los despliegues anteriores | Vercel → el proyecto → *Deployments* → *Instant Rollback* |
| **Configuración** (variables de Railway) | Documentada (nombres y para qué sirve cada una, nunca los valores) | [despliegue.md](despliegue.md), paso 2 y "Pagos reales" | — | Se vuelven a cargar en Railway |

Los **valores** secretos (contraseñas, claves de APIs, la clave privada de la plataforma) no se guardan en el repo: los tiene el equipo, fuera de GitHub.

## Algunas palabras

- **Dump** (o volcado): un archivo con todas las instrucciones SQL para reconstruir la base desde cero (`CREATE TABLE …` y los `INSERT …` con los datos). Es una foto de la base en un momento. Lo genera `mysqldump`.
- **Backup**: hacer ese dump y guardarlo **en otro lugar**, separado de la base.
- **Restore**: el camino inverso. Si la base se pierde o se rompe, se carga el dump en una base vacía y queda como estaba en el momento del backup.

## El backup propio, paso a paso

Lo hace el workflow [`.github/workflows/backup-bd.yml`](../.github/workflows/backup-bd.yml), en GitHub Actions:

1. **Cuenta las filas** de cada tabla de producción.
2. **Hace el dump** con `mysqldump --single-transaction`: una foto consistente de todas las tablas, sin bloquear la base (los usuarios siguen usando la aplicación mientras tanto). Comprueba que el dump esté completo.
3. **Lo comprime y lo cifra** con AES-256 y la clave `BACKUP_CLAVE`. El backup tiene datos personales (nombres, mails, DNI), así que nunca se guarda sin cifrar: sin la clave, el archivo no se puede leer.
4. **Lo restaura de prueba** en un MySQL vacío que se crea solo para eso, y compara las filas de cada tabla con las del paso 1. El resultado queda en el resumen de la ejecución.
5. **Lo guarda 30 días** como artifact: el `.sql.gz.gpg` (el backup) y el `.filas.tsv` (las filas de cada tabla).

**Cuándo corre:** lo **pide el cron de Railway**. El horario propio de GitHub (cada hora, en el minuto 17) no alcanzaba: GitHub demora o saltea ejecuciones programadas. Medido el 19/12/2026: la mitad de los backups salió más de 15 horas después del anterior, y el peor caso fue de 39 horas. Por eso las tareas frecuentes de Railway, que corren puntuales cada 10 minutos, se fijan cuándo fue el último backup y, si tiene más de una hora, lo piden con "Run workflow" por la API de GitHub ([`scripts/pedir-backup.php`](../scripts/pedir-backup.php)). Necesitan la variable `GITHUB_TOKEN_BACKUP` ([despliegue.md](despliegue.md), tareas programadas). El horario de GitHub queda como respaldo, por si Railway falla. Para hacer uno en el momento (por ejemplo, antes de una migración): GitHub → **Actions → Backup de la base → Run workflow**.

| Quién lo dispara | Cada cuánto | Si falla |
|---|---|---|
| Cron `frecuentes` de Railway | Lo pide si el último tiene más de 55 minutos (revisa cada 10) | Si un backup falló, lo vuelve a pedir a la hora |
| Horario de GitHub (respaldo) | "Cada hora", pero GitHub lo saltea seguido | — |

**Nunca escribe en producción**: solo la lee.

### Configuración (una sola vez)

En el repo del back → **Settings → Secrets and variables → Actions → New repository secret**:

| Secret | Qué va |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Los datos de conexión a Aiven (los mismos que en Railway) |
| `BACKUP_CLAVE` | Una clave larga para cifrar los backups |

> **Guardá `BACKUP_CLAVE` también fuera de GitHub** (en un gestor de contraseñas). GitHub no deja volver a verla, y **sin esa clave los backups no se pueden abrir**.

El certificado de Aiven (`certificados/aiven-ca.pem`) ya está en el repo: la conexión va cifrada y se verifica que el servidor sea el de Aiven.

## Cómo se restaura

Hay dos formas: **desde GitHub Actions** (la recomendada: no hace falta instalar nada ni tener la clave en la PC) o **desde la PC**, con el mismo script.

### Desde GitHub Actions (el entorno desplegado)

Lo hace el workflow [`.github/workflows/restaurar-bd.yml`](../.github/workflows/restaurar-bd.yml):

1. GitHub → **Actions → Restaurar un backup → Run workflow**.
2. Completar (o dejar como está):

   | Campo | Qué va | Por defecto |
   |---|---|---|
   | Número de la ejecución del backup | El de una ejecución de "Backup de la base" (está en su URL: `/actions/runs/<número>`) | Vacío: el último backup que salió bien |
   | Base nueva donde restaurar | Tiene que empezar con `alojamiento_restaurada` | `alojamiento_restaurada` |
   | Reemplazar | Si esa base ya existe de una restauración anterior, la borra y la vuelve a crear | No |

3. El workflow baja el backup, lo descifra con `BACKUP_CLAVE`, lo carga en esa base **del mismo servidor de Aiven** y compara las filas. En el **resumen de la ejecución** quedan: qué backup se usó, en qué base, cuánto tardó y la tabla de filas (backup vs. restaurada).

**Protecciones, para no pisar producción nunca:**

| Si… | El workflow… |
|---|---|
| El destino es la base de producción (`DB_NAME`) | Se niega |
| El nombre no empieza con `alojamiento_restaurada` | Se niega |
| La base de destino ya tiene tablas y no se marcó "Reemplazar" | Se niega (lo controla `restaurar-backup.sh`) |
| Se marcó "Reemplazar" | Solo puede borrar una base `alojamiento_restaurada…`, nunca producción |
| Alguien lo corre dos veces a la vez | La segunda espera a que termine la primera |

Usa los mismos secrets que el backup (`DB_*` y `BACKUP_CLAVE`). El usuario de Aiven (`avnadmin`) tiene que poder crear y borrar bases; el de Aiven por defecto puede.

> Después de una prueba, borrar la base restaurada (en Aiven, o volviendo a correr el workflow con otra base y "Reemplazar"): ocupa lugar en el plan gratuito.

El script [`scripts/backup/restaurar-backup.sh`](../scripts/backup/restaurar-backup.sh) descifra el backup, lo carga en una base y compara las filas. **Solo restaura sobre una base vacía**: si la base de destino ya tiene tablas, se niega. Así no se puede pisar producción por error.

### Probarlo en la PC (Git Bash)

1. GitHub → **Actions → Backup de la base →** la ejecución → **Artifacts** → descargar `backup-…` y descomprimir el `.zip`.
2. En Git Bash, desde la carpeta del back:

   ```bash
   bash scripts/backup/restaurar-backup.sh ~/Downloads/backup-123/alojamiento-20261113-0700.sql.gz.gpg alojamiento_restaurada ~/Downloads/backup-123/alojamiento-20261113-0700.filas.tsv
   ```

   Pide la contraseña del MySQL local y la clave del backup. Crea la base `alojamiento_restaurada` y muestra una tabla con las filas de cada tabla (backup vs. restaurada).
3. Al terminar, borrar la base de prueba: `DROP DATABASE alojamiento_restaurada;`

### Ante un desastre (se perdió la base de producción)

**Con GitHub Actions** (lo más rápido):

1. **Actions → Restaurar un backup → Run workflow**, con la base `alojamiento_restaurada` (o `alojamiento_restaurada_<fecha>`).
2. Revisar en el resumen que estén todas las tablas con sus filas.
3. En Railway, cambiar `DB_NAME` por esa base en el back y en los dos crons. Railway vuelve a desplegar solo.
4. Verificar `https://<back>/estado` → `"base_de_datos": "ok"`, y la pantalla **Estado del sistema** del backoffice.

**Desde la PC** (si GitHub no está disponible):

1. Crear una base **vacía** en Aiven (o un servicio nuevo).
2. Restaurar el último backup ahí, con las variables `DESTINO_HOST`, `DESTINO_PORT`, `DESTINO_USER`, `DESTINO_PASS` y `DESTINO_SSL_CA=certificados/aiven-ca.pem`:

   ```bash
   DESTINO_HOST=<host de Aiven> DESTINO_PORT=<puerto> DESTINO_USER=avnadmin DESTINO_SSL_CA=certificados/aiven-ca.pem \
     bash scripts/backup/restaurar-backup.sh alojamiento-<fecha>.sql.gz.gpg alojamiento_nueva alojamiento-<fecha>.filas.tsv
   ```

3. En Railway, cambiar `DB_NAME` (y `DB_HOST`, si es otro servicio) en el back y en los dos crons. Railway vuelve a desplegar solo.
4. Verificar `https://<back>/estado` → `"base_de_datos": "ok"`.

Se pierde lo que pasó entre el último backup y el desastre (la idea es una hora; en la práctica, lo que haya tardado GitHub: ver arriba). Los **pagos** no se pierden: están en la blockchain, y el contrato guarda cuánto se pagó y devolvió de cada reserva.

## Cómo se verifica

- **En la app:** la pantalla **Estado del sistema** del backoffice muestra las últimas ejecuciones del backup, de la restauración y del monitor ([observabilidad.md](observabilidad.md)).
- **Cada hora:** la ejecución del workflow en verde = el backup se hizo **y** se restauró bien. Si falla, GitHub avisa por mail (a quien agregó el workflow) y la ejecución queda en rojo en **Actions**.
- En el resumen de cada ejecución está la tabla de filas (backup vs. restaurada), como evidencia.

## Límites

- El backup está programado cada hora, pero GitHub saltea ejecuciones: pueden pasar muchas horas entre uno y otro. Antes de algo delicado, correrlo a mano. No es una réplica en tiempo real.
- Los artifacts de GitHub duran 30 días; para guardar uno más tiempo, se descarga.
- Una diferencia de pocas filas en la prueba puede ser normal: alguien usó la aplicación entre el conteo y el dump. Lo que nunca puede pasar es que falte una tabla (eso hace fallar la prueba).
