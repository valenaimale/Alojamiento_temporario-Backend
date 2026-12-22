# Despliegue

El sistema se despliega en tres servicios, uno por pieza:

| Pieza | Servicio | Qué corre ahí |
|---|---|---|
| **Frontend** | [Vercel](https://vercel.com) | Los archivos HTML, CSS y JS del repo `Alojamiento_temporario-Frontend` |
| **Backend** | [Railway](https://railway.app) | El backend PHP de este repo, como contenedor de Docker (`Dockerfile` de la raíz) |
| **Base de datos** | [Aiven](https://aiven.io/free-mysql-database) | MySQL 8, plan gratis (1 GB) |

```
                    ┌──────────────── Vercel ────────────────┐
Navegador ──────────►  /vistas/...  →  archivos del frontend  │
   (un solo sitio:  │  /api/...     →  se reenvía a Railway ──┼──► Backend PHP (Railway) ──► MySQL (Aiven, con SSL)
   alojamiento...   └─────────────────────────────────────────┘
   .vercel.app)
```

## La decisión clave: el frontend reenvía `/api` al backend

Desplegados, el frontend y el backend quedan en dominios distintos (`*.vercel.app` y `*.up.railway.app`). Para el navegador, eso es "otro sitio", igual que pasaba en desarrollo con `localhost` y `127.0.0.1`: la cookie de sesión `SameSite=Lax` no viajaría, y los navegadores bloquean cada vez más las cookies entre sitios distintos.

Para evitarlo, el frontend **no llama directo a Railway**. Llama a `/api/...` en su **propio dominio**, y Vercel reenvía esas peticiones al backend (un *rewrite*, configurado en `vercel.json`). Así:

- Para el navegador, frontend y backend son **el mismo sitio**: la cookie de sesión funciona sin cambios.
- No hace falta CORS (igual quedó configurado, por si se llama al backend directamente).
- La dirección real del backend aparece en un solo archivo (`vercel.json`), no en el código.

---

## Cambios en el código para poder desplegar

**Nada de esto cambia el desarrollo local:** con `php -S` y Live Server todo funciona igual que antes, y no hay que tocar `phinx.php` ni `config/configuracion.php`.

### Backend

| Archivo | Cambio | Por qué |
|---|---|---|
| `config/Config.php` | Cada clave se puede definir con una **variable de entorno**: el nombre en mayúsculas y con `_` en lugar de `.` (`smtp.host` → `SMTP_HOST`, `app.url_front` → `APP_URL_FRONT`). Si no existe `config/configuracion.php`, usa los valores de `configuracion.example.php`. Además, `Config::obtener($clave, $porDefecto)` acepta un valor por defecto | Desplegado no existe `configuracion.php` (está en el `.gitignore`). La configuración va en las variables de entorno de Railway, sin archivos con contraseñas en el repo |
| `config/configuracion.example.php` | Nueva clave `sesiones.cookie_segura` | Para activar `secure` en la cookie de sesión con HTTPS |
| `database/Conexion.php` | Funciona **sin `phinx.php`**, solo con variables de entorno: `DB_HOST`, `DB_PORT`, `DB_NAME` (nueva), `DB_USER`, `DB_PASS`. Y **SSL**: con `DB_SSL_CA` (o `mysql_attr_ssl_ca` en `phinx.php`) usa el certificado para conectarse cifrado | Desplegado no existe `phinx.php`. Aiven exige conexión cifrada |
| `bootstrap/bootstrap.php` | **CORS** también acepta la URL del frontend (`app.url_front`). **La cookie de sesión** usa `secure` si `sesiones.cookie_segura` es `1` | Producción usa HTTPS: con `secure`, la cookie solo viaja cifrada |
| `Dockerfile` (raíz, **nuevo**) | Imagen de producción: instala las dependencias con Composer (sin las de desarrollo), copia el código y arranca `php -S` en el puerto de la variable `PORT` | Railway construye y ejecuta esta imagen. Es distinta de `docker/php/Dockerfile`, que es solo para la demo de escalado y no copia el código |
| `.dockerignore` (**nuevo**) | Deja afuera de la imagen `phinx.php`, `config/configuracion.php`, `docker/backend.env`, `cookies.txt`, `vendor/` y `.git/` | Que ningún dato sensible quede dentro de la imagen |
| `certificados/` (**nueva**) | Acá va `aiven-ca.pem`, el certificado CA de Aiven | Lo necesita el backend desplegado para la conexión SSL. Es **público** (no es una contraseña), por eso puede estar en el repo |

### Frontend

| Archivo | Cambio | Por qué |
|---|---|---|
| `funcionalidades/sesion.js` | Nueva constante `URL_BACK`: vale `http://localhost:8000` en `localhost` (Live Server) y `/api` en cualquier otro dominio | Antes, `http://localhost:8000` estaba escrito en 11 `fetch`. Ahora la dirección del backend está en un solo lugar y cambia sola según dónde corre |
| 9 archivos de `funcionalidades/` | Los `fetch` usan `URL_BACK + '/ruta'` | Todas las páginas cargan `sesion.js` antes que su propio JS, así que la constante ya existe |
| `vercel.json` (**nuevo**) | `/api/...` se reenvía a Railway, y `/` redirige a `vistas/homes/index-sin-sesion.html` | El *rewrite* explicado arriba. La redirección, porque no hay un `index.html` en la raíz |

---

## Paso a paso

El orden importa: cada pieza necesita la dirección de la anterior.

### 1. Base de datos (Aiven)

1. Crear el servicio MySQL. El que usamos hoy tiene **8 GB** de disco (es el valor de `DB_CAPACIDAD_GB`) y acepta **46 conexiones** a la vez (`SHOW VARIABLES LIKE 'max_connections'`).
2. En la sección de bases de datos del servicio, crear la base **`alojamiento`**.
3. En "Información de conexión", descargar el **CA certificate** y guardarlo como `certificados/aiven-ca.pem` en este repo (se commitea).
4. Crear las tablas desde la máquina de un integrante. En `phinx.php`, completar el entorno `production` con los datos de Aiven:

   ```php
   'production' => [
       'adapter' => 'mysql',
       'host' => '<host de Aiven>',
       'name' => 'alojamiento',
       'user' => 'avnadmin',
       'pass' => '<contraseña de Aiven>',
       'port' => '<puerto de Aiven>',
       'charset' => 'utf8mb4',
       'mysql_attr_ssl_ca' => __DIR__ . '/certificados/aiven-ca.pem',
   ],
   ```

   Y ejecutar:

   ```bash
   vendor/bin/phinx migrate -e production
   ```

> El plan gratis se **apaga si no se usa** por un tiempo (Aiven avisa por mail). Antes de una presentación, entrar a la consola y verificar que el servicio diga "En ejecución".

> **Aiven usa el modo SQL `ANSI`**, más estricto que el MySQL que instalamos localmente. Lo más importante: **las comillas dobles indican nombres de columnas, no textos**. En `WHERE rol = "huesped"`, Aiven busca una *columna* llamada `huesped`, y la consulta falla, aunque en desarrollo funcione. **En SQL, los textos van siempre entre comillas simples** (`WHERE rol = 'huesped'`), o mejor, como parámetros de una sentencia preparada. Hoy ninguna consulta del proyecto usa comillas dobles: se probó el registro, el login, la sesión, "hacerme propietario", los datos fiscales y el backoffice contra Aiven.

### 2. Backend (Railway)

1. En Railway: **New Project → Deploy from GitHub repo →** `Alojamiento_temporario-Backend`. Railway detecta el `Dockerfile` de la raíz y construye la imagen.
2. En el servicio → **Variables**, cargar:

   | Variable | Valor |
   |---|---|
   | `DB_HOST` | El host de Aiven |
   | `DB_PORT` | El puerto de Aiven |
   | `DB_NAME` | `alojamiento` |
   | `DB_USER` | `avnadmin` |
   | `DB_PASS` | La contraseña de Aiven |
   | `DB_SSL_CA` | `certificados/aiven-ca.pem` |
   | `SESIONES_COOKIE_SEGURA` | `1` |
   | `APP_URL_FRONT` | La URL de Vercel (se completa en el paso 4). La usan CORS y el enlace del mail de verificación |
   | `MAIL_TRANSPORTE` | `brevo` (ver "Mails" más abajo) |
   | `BREVO_API_KEY` | La clave de la API de Brevo |
   | `SMTP_REMITENTE` | El mail remitente, **verificado en Brevo** |
   | `SMTP_NOMBRE_REMITENTE` | `Alojamiento temporario` |
   | `CLOUDINARY_API_KEY` | La clave de la API de Cloudinary (Settings → API Keys). Firma las subidas de fotos |
   | `CLOUDINARY_API_SECRET` | El secreto de esa clave. **Solo acá**: nunca en el repo ni en el front |
   | `METRICAS_TOKEN` | El token con el que Grafana Cloud lee `/metricas` (`openssl rand -hex 24`). Sin esta variable, la ruta no existe ([observabilidad.md](observabilidad.md), sección 6) |
   | `DB_CAPACIDAD_GB` | El disco del plan de Aiven, en GB: contra esto se calcula el porcentaje usado. Hoy, `8` |
   | `PHP_CLI_SERVER_WORKERS` | `8`: cuántos pedidos atiende a la vez cada réplica. Con 2 réplicas son hasta 16 conexiones a MySQL, y hasta 32 mientras un despliegue tiene las réplicas viejas y las nuevas: entra en las 46 que acepta Aiven, con margen para los crons |

   `PORT` **no** se carga: la define Railway sola.
3. En **Settings → Networking → Generate Domain**, generar la URL pública (algo como `alojamiento-backend.up.railway.app`).
4. Probar: `https://<url-de-railway>/estado` tiene que responder `200` con `{"estado":"ok",...,"chequeos":{"base_de_datos":"ok"}}`.
5. Activar el pipeline CI/CD (ver la sección siguiente).

### 3. Frontend (Vercel)

1. En `vercel.json`, reemplazar `REEMPLAZAR-CON-LA-URL-DE-RAILWAY.up.railway.app` por la URL del paso 2.3, y commitear.
2. En Vercel: **Add New → Project →** importar `Alojamiento_temporario-Frontend`.
   - *Framework Preset*: **Other**.
   - Sin *Build Command* ni *Output Directory*: son archivos estáticos, se sirven tal cual.
3. **Deploy**. Vercel da una URL como `alojamiento-temporario.vercel.app`.

### 4. Conectar las dos puntas

En Railway, cargar `APP_URL_FRONT` con la URL de Vercel (sin `/` al final). Railway vuelve a desplegar solo.

### 5. Verificar

1. `https://<url-de-vercel>/` → lleva a la página de inicio.
2. `https://<url-de-vercel>/api/estado` → responde el backend, a través de Vercel.
3. Registrarse, iniciar sesión, entrar al perfil y cerrar sesión. En F12 → *Application → Cookies* tiene que aparecer `PHPSESSID` **en el dominio de Vercel**, con `Secure` y `HttpOnly`.
4. En Aiven, la tabla `usuarios` tiene el usuario nuevo.

---

## Pipeline CI/CD

Todo el pipeline corre en **GitHub Actions** (`.github/workflows/ci.yml`): la **integración continua** (CI) verifica cada cambio y el **despliegue continuo** (CD) lleva a producción, solo, cada cambio que entra a `main`, **pero solo si pasó todos los controles**:

```
PR mergeado en main → lint → tests → build de la imagen → deploy a Railway → health check (Railway) → verificación de /estado → smoke
                       └─────────── si algo falla acá, el deploy ni se ejecuta: producción sigue con la versión anterior
```

| Paso | Dónde | Qué hace |
|---|---|---|
| **`main` protegida** | GitHub → **Settings → Rules** (regla "Proteger main") | Nadie hace push directo a `main`: todo entra por pull request, y el PR se puede mergear solo si el CI pasó |
| **CI** | Jobs `Lint y tests (PHPUnit)` y `Build de la imagen de producción (Docker)` | En cada push y PR: lint de PHP, tests unitarios y de integración (contra MySQL y Mailpit reales), y build de la imagen de Docker. Ver `tests/README.md` |
| **CD: deploy** | Job `Deploy a Railway (producción)` | Solo en un push a `main` y solo si los dos jobs anteriores pasaron. Usa la herramienta oficial de Railway (`railway up`) con un token guardado como secreto del repo (`RAILWAY_TOKEN`) |
| **Health check** | Railway → **Settings → Deploy → Healthcheck Path** = `/estado` | Antes de pasarle el tráfico a la versión nueva, Railway consulta `/estado`. Si no responde `200` (por ejemplo, porque no se conecta a la base), descarta esa versión y sigue la anterior |
| **Verificación** | Job `Verificar producción (/estado)` | Espera a que producción responda con **el commit recién desplegado** y la base funcionando. Si no pasa en 6 minutos, el pipeline queda en ❌ |
| **Smoke** | Job `Smoke de producción (Playwright)` | Con la versión nueva ya respondiendo, un navegador recorre la app desplegada con los tests de solo lectura de `e2e/smoke/` del front: `/api/estado` por Vercel, el inicio con sus destinos, una búsqueda con su detalle y el inicio de sesión. Detecta lo que `/estado` no ve (CORS, la redirección de Vercel, pantallas rotas). No modifica nada. El front corre el mismo smoke después de cada deploy de Vercel y todos los días a las 8 |
| **Rollback** | Railway → **Deployments** → una versión anterior → **Redeploy**. En Vercel: **Deployments** → **Promote to Production** | Volver a una versión anterior con un clic, sin tocar el código |

**El despliegue automático de Railway está apagado** (Railway → **Settings → Source → Auto deploy is disabled**): la única forma de llegar a producción es este pipeline.

`/estado` informa qué commit está corriendo (`"version"`): el pipeline lo escribe en `version.txt` justo antes de desplegar. Así se comprueba que se desplegó la versión esperada.

### Configuración (una sola vez)

1. **Railway:** el proyecto → **Settings → Tokens** → crear un token para el entorno *production*.
2. **GitHub:** el repo → **Settings → Secrets and variables → Actions → New repository secret** → nombre `RAILWAY_TOKEN`, valor: el token. GitHub lo guarda cifrado y nunca lo muestra en los logs.
3. **Railway:** **Settings → Deploy → Healthcheck Path** = `/estado`, y el despliegue automático **apagado**.

> **Si Aiven está apagado** (se apaga por inactividad), el health check falla y Railway no despliega. Es lo correcto: no tiene sentido publicar una versión que no puede usar la base. Antes de trabajar, encender Aiven.

El frontend (Vercel) se despliega en cada push sin esperar a un CI: son archivos estáticos sin lógica de servidor para testear.

---

## Mails

**Railway bloquea el SMTP saliente en los planes Free, Trial y Hobby** (puertos 25, 465, 587 y 2525): por SMTP no sale ningún mail. Por eso en producción los mails (verificación y avisos al administrador) se mandan por la **API HTTPS de Brevo**, que Railway sí deja salir. En desarrollo y en el CI se siguen mandando por SMTP a Mailpit. Lo elige `MAIL_TRANSPORTE` (`smtp` o `brevo`); el código está en `mail/EnviadorMail.php`.

En Brevo (plan gratis, 300 mails por día):

1. **Remitente:** ⚙️ → *Remitentes, dominios e IP dedicadas* → *Remitentes* → agregarlo y confirmarlo desde el mail que llega. Sin verificar, Brevo rechaza los envíos.
2. **Clave de la API:** ⚙️ → *SMTP y API* → *Claves API* → nueva clave **restringida**, con permiso **Todos** solo en *Emails transaccionales*. Caduca tras 90 días sin uso: si pasa, se crea otra y se reemplaza en Railway.
3. **Bloqueo por IP:** ⚙️ → *Seguridad* → *IP autorizadas* → **desactivado para las claves API**. Railway (Hobby) no tiene IP fija, y con el bloqueo Brevo rechazaría los envíos con el mismo error que una clave mala.
4. En Railway, cargar `MAIL_TRANSPORTE`, `BREVO_API_KEY`, `SMTP_REMITENTE` y `SMTP_NOMBRE_REMITENTE` (tabla del paso 2).

Si un mail no sale, el registro funciona igual: el motivo queda en los logs de Railway (por ejemplo, `Brevo rechazó el mail (HTTP 401)`). Sin dominio propio, algunos mails pueden caer en **spam**.

---

## Pagos reales (blockchain)

Por defecto los pagos son **simulados** (`PAGOS_VERIFICADOR` y `PAGOS_FIRMADOR` en `simulado`): no se usa la red. Para cobrar con el contrato `PasarelaPago` en Base Sepolia (decisiones #46 a #56 de `pagos-decisiones.md`):

### 1. Variables del servicio del backend

| Variable | Valor |
|---|---|
| `BLOCKCHAIN_RPC_URL` | `https://sepolia.base.org` |
| `CONTRATO_DIRECCION` | `0x00E210a57DC178a9c8bBDAdEf130A86434BFafdd` (desde el 20/11, con el pago grupal; el anterior era `0xF9d86D0e7c3D2520103fD11e64174C9e6BcFc0F4`) |
| `PLATAFORMA_CLAVE_PRIVADA` | La clave de la billetera dueña del contrato. **Solo acá**: nunca en el repo ni en un chat |
| `BLOCKCHAIN_RED` | Opcional: `84532` por defecto |

### 2. Antes de activar (con `railway ssh`, en el servicio del backend)

```
php scripts/verificar-blockchain.php                # todo tiene que dar OK (la clave es la de la dueña, hay ETH para el gas)
php scripts/borrar-reservas-simuladas.php           # lista las reservas de prueba de los pagos simulados
php scripts/borrar-reservas-simuladas.php --borrar  # las borra (no se puede deshacer)
```

### 3. Activar

En el servicio del backend: `PAGOS_VERIFICADOR` = `blockchain` y `PAGOS_FIRMADOR` = `blockchain` (literal, en minúsculas). Railway vuelve a desplegar solo. Para volver atrás, se ponen en `simulado`.

### 4. Tareas programadas (dos servicios con cron)

Cada una es un **servicio nuevo** del mismo proyecto, desde el mismo repo, que arranca, corre sus scripts y termina:

1. **New → GitHub Repo →** `Alojamiento_temporario-Backend` (usa el mismo `Dockerfile`).
2. En **Variables**, las mismas del backend. Lo más simple es referenciarlas: `DB_HOST` = `${{<servicio del backend>.DB_HOST}}`, y lo mismo con las demás (las de la base, las de los mails y las de la red).
3. En **Settings → Deploy**:
   - **Custom Start Command:** `php scripts/tareas-programadas.php frecuentes` (o `diarias`). Es obligatorio: sin él arrancaría el servidor web, que nunca termina.
   - **Cron Schedule:** `*/10 * * * *` para `frecuentes`, y `0 9 * * *` para `diarias` (Railway usa UTC: son las 6 de Argentina).
   - `frecuentes` anota las reservas expiradas sin seña, pasa a **no-show** las confirmadas sin ingreso con el plazo vencido (decisión #67), pasa a **finalizada** las que terminaron ayer o antes y nadie les registró el egreso, reintenta las devoluciones, genera las liquidaciones y las **paga** con `liquidar` del contrato; `diarias` cancela los saldos vencidos y manda los recordatorios. La lista está en `scripts/tareas-programadas.php`.
4. Sin dominio público: no atienden pedidos web.
5. **Backup puntual** (solo en `frecuentes`): la variable `GITHUB_TOKEN_BACKUP`, un token de GitHub *fine-grained* con acceso **solo** al repo del back y el permiso **Actions: Read and write**. Con eso, `frecuentes` se fija cuándo fue el último backup y, si tiene más de una hora, lo pide con "Run workflow" (`scripts/pedir-backup.php`, [backups.md](backups.md)). Sin la variable no hace nada.

Lo que imprime cada corrida queda en los logs del servicio. Si una tarea falla, la corrida termina con error y Railway la marca.

### 5. Probar de punta a punta

Con MetaMask en Base Sepolia y ETH de prueba de un faucet: pagar una seña, ver el evento `PagoRealizado` en BaseScan, cancelar y ver la devolución (`Devolucion`) en BaseScan.

### 6. Cambiar de contrato (reserva grupal, 20/11)

La reserva grupal necesita un contrato nuevo, con `pagarSenaGrupal` y `pagarSaldoGrupal` (decisión #76 de `pagos-decisiones.md`). Un contrato desplegado no se puede modificar: se despliega otro, con otra dirección. El front no guarda la dirección (se la pide al back en cada pago), así que **solo cambia `CONTRATO_DIRECCION` en Railway**.

El back habla con un solo contrato, y el ETH de cada reserva quedó en el anterior. Por eso **se borran todas las reservas**: al 20/11 son todas de prueba. Si no, el cron intentaría devolver o liquidar contra el contrato nuevo reservas que no están ahí. El ETH de prueba que quedó en el contrato anterior se pierde, y no tiene valor.

Antes de empezar: el PR con `scripts/borrar-reservas-de-prueba.php` tiene que estar mergeado y desplegado en Railway. Conviene avisar al equipo, porque se pierden las reservas de prueba.

1. **Desplegar el contrato nuevo** (repo de contratos, en `main` actualizado; el `.env` con `PLATAFORMA_DIRECCION` y `ETHERSCAN_API_KEY` es el de la primera vez):
   ```bash
   forge test
   forge script script/Desplegar.s.sol --rpc-url base_sepolia --account plataforma --broadcast --verify
   ```
   La dueña tiene que ser la **misma billetera** de `PLATAFORMA_CLAVE_PRIVADA` en Railway. Anotar la dirección que imprime ("PasarelaPago desplegado en: 0x…").
2. **Borrar las reservas** (`railway ssh`, en el servicio del backend):
   ```bash
   php scripts/borrar-reservas-de-prueba.php                                  # muestra qué borraría
   php scripts/borrar-reservas-de-prueba.php --borrar --son-todas-de-prueba   # las borra
   ```
3. **Cambiar `CONTRATO_DIRECCION`** en las Variables del servicio del backend y en los dos servicios del cron, si no la referencian. Railway vuelve a desplegar solo.
4. **Verificar**: `php scripts/verificar-blockchain.php` (con `railway ssh`) tiene que dar todo OK con la dirección nueva. Después, correr el smoke del front a mano (Actions → Smoke → Run workflow).
5. **Probar de punta a punta** una reserva grupal con MetaMask: buscar para 8 personas en Mar de las Pampas, de 4 noches o más, y pagar la seña. En BaseScan tiene que verse **una** transacción `pagarSenaGrupal` con un `PagoRealizado` por unidad.
6. Actualizar la dirección en este documento, en `config/configuracion.example.php` y en el README y `docs/contrato.md` del repo de contratos (con el registro de `broadcast/`).

---

## Backups

La base tiene un backup automático de Aiven y uno propio, cifrado, que hace GitHub Actions todos los días y que se restaura de prueba en cada ejecución. Qué se respalda, dónde queda y cómo se restaura: [backups.md](backups.md).

## Migraciones: se aplican solas al mergear

Nadie corre `phinx migrate` a mano en producción. Al mergear a `main`, el job `migrar` de `.github/workflows/ci.yml` ejecuta `php scripts/migrar-produccion.php` después de los tests y el build, y **antes** de desplegar en Railway:

```
tests + imagen  →  migrar (Aiven)  →  deploy a Railway  →  verificación  →  smoke
```

| Qué hace | Por qué |
|---|---|
| Aplica **todas** las migraciones pendientes, en orden de versión | Cualquiera del equipo mergea un PR con una migración y llega sola a producción |
| También una pendiente más vieja que la última aplicada | Dos PRs con migraciones que se mergean en otro orden |
| Si falla, el deploy no se ejecuta | Producción sigue con el código anterior, en vez de código nuevo sobre una base vieja (lo que pasó con el #66 el 30/11) |
| Exige que la base ya tenga historial en `phinxlog` | Si `DB_NAME` apuntara a otra base, no arma una desde cero |
| Toma un candado de MySQL | Dos despliegues no migran a la vez |
| No carga seeds | El seeder es solo para desarrollo y E2E |

Usa los mismos secretos `DB_*` y el certificado TLS que el backup de Aiven; no hace falta `phinx.php` en la imagen ni en el CI.

**Al escribir una migración**, tené en cuenta que mientras se aplica todavía sirve el backend anterior:

- agregar una tabla, una columna con valor por defecto o que acepte `NULL`, o un índice: sin problema;
- borrar o renombrar algo que el código actual usa: en **dos PRs**. Primero el código deja de usarlo; cuando eso está en producción, otro PR con la migración que lo borra;
- quien revisa el PR mira la migración con el mismo cuidado que el código: se va a aplicar sola.


---

## Limitaciones conocidas

- **Sesiones:** el back corre con 2 réplicas y las sesiones en un Redis de Railway (`SESIONES_DRIVER=redis` y `REDIS_URL`; los pasos están en [escalado-horizontal.md](escalado-horizontal.md), "En producción"). El Redis es uno solo: si se cae, nadie puede iniciar sesión hasta que vuelva.
- **`php -S`** es un servidor de desarrollo. Por defecto atiende de a una petición por vez; en producción, con `PHP_CLI_SERVER_WORKERS`, cada réplica atiende varias. Alcanza para la entrega; para tráfico real se usaría Nginx con PHP-FPM.
- **El plan gratis de Aiven** se apaga por inactividad, no tiene alta disponibilidad, y está pensado para pruebas.
