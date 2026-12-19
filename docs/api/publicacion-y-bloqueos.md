# API: publicación y fechas bloqueadas de una unidad (US3.1, US3.3)

Publicar una unidad (que aparezca en la búsqueda), pausarla, y bloquear las fechas que no se pueden reservar en la plataforma. Las convenciones generales (URL base, formato de los errores, sesiones) están en el `Readme.md`, sección "API: rutas y contratos".

Todas las rutas necesitan sesión iniciada (el `fetch` lleva `credentials: 'include'`). Para cualquier ruta de esta página:

| Código | Cuerpo | Cuándo |
|---|---|---|
| `401` | `{"error": "No hay sesión iniciada"}` | No hay sesión, o expiró. |
| `403` | `{"error": "No tenés permiso para hacer esto"}` | Publicar y pausar: el usuario no es propietario (por ejemplo, el administrador de la unidad). |
| `404` | `{"error": "No encontramos esa unidad"}` | La unidad no existe, o el usuario no puede trabajar sobre ella. |
| `422` | `{"error": "Unidad inválida"}` | Falta el id de la unidad (`id` en los `GET`, `unidad_id` en los `POST`), o no es un entero positivo. |

**Fechas:** siempre `AAAA-MM-DD`. Son **noches**: un bloqueo del 05/10 al 10/10 son 6 noches (del 5 al 10, las dos incluidas). "Hoy" es la fecha de Argentina.

## Publicación

Una unidad nace en **borrador** (no aparece en la búsqueda). El propietario la **publica** cuando cumple las reglas de publicación, y la puede **pausar** (sale de la búsqueda pero conserva sus reservas) y volver a publicar.

Las reglas de publicación son las mismas que muestra el resumen de la unidad (`faltantes` en `GET /unidades/resumen`):
- cada noche **desde mañana hasta dentro de 6 meses** (parámetro `meses_precios_para_publicar`) tiene precio vigente o está bloqueada (una noche bloqueada no necesita precio);
- al menos una foto.

Se exigen **al publicar**: una unidad publicada no se despublica sola si con el tiempo le quedan menos meses con precio. El resumen de la unidad dice hasta cuándo tiene precios (`precios_hasta`).

### Publicar

```
POST /unidades/publicar
{"unidad_id": 5}
```

Solo el propietario.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Publicaste la unidad: ya aparece en la búsqueda", "estado_publicacion": "publicada"}` | Estaba en borrador o pausada y cumple las reglas. |
| `200` | `{"ok": "La unidad ya está publicada", "estado_publicacion": "publicada"}` | Ya estaba publicada: no cambia nada. |
| `409` | `{"error": "No se puede publicar: la unidad está fuera de servicio"}` | La unidad no está disponible por un daño (Épica 8). |
| `422` | `{"error": "Para publicarla te falta completar algunas cosas", "faltantes": ["Cargá el precio de todas las noches hasta el 29/04/2027 (te faltan 23)", "Subí al menos una foto", "Marcá en el mapa dónde queda el alojamiento (Ubicación en el mapa)"]}` | No cumple alguna regla: precios de los próximos meses, al menos una foto y el punto en el mapa (decidido el 09/12: la búsqueda es por mapa). `faltantes` dice cuáles. |

### Pausar

```
POST /unidades/pausar
{"unidad_id": 5}
```

Solo el propietario.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Pausaste la unidad: ya no aparece en la búsqueda. Sus reservas siguen en pie", "estado_publicacion": "pausada"}` | Estaba publicada. |
| `200` | `{"ok": "La unidad ya está pausada", "estado_publicacion": "pausada"}` | Ya estaba pausada: no cambia nada. |
| `409` | `{"error": "La unidad no está publicada"}` | Está en borrador: no se pausa algo que nunca se publicó. |

## Fechas bloqueadas

Noches que **no se pueden reservar** en la plataforma: se reservaron por otro medio, hay mantenimiento, daños, el propietario no quiere recibir reservas, etc. Las manejan **el propietario y el administrador asignado**.

- **El motivo es solo para ellos** (para recordar por qué se bloqueó). **El huésped nunca lo ve:** para él, la noche está "ocupada".
- **Las noches pasadas no se bloquean ni se liberan.**
- Dos bloqueos de la misma unidad no comparten ninguna noche.
- **Pendiente (Épica 4):** un bloqueo no va a poder pisar noches con reservas de la plataforma (sería una cancelación del propietario, que tiene su propio trato).

| `motivo` | Qué significa |
|---|---|
| `reserva_externa` | Reserva por otro medio (Airbnb, Booking…) |
| `mantenimiento` | Mantenimiento o arreglos |
| `danio` | Daños en la unidad |
| `uso_personal` | El propietario no quiere recibir reservas en esas fechas |
| `otro` | Otro motivo: lo explica `detalle`, que en este caso es obligatorio |

### Listar

```
GET /unidades/bloqueos?id=5
```

Los bloqueos que **todavía no terminaron** (incluye los que están en curso), ordenados por la primera noche.

| Código | Cuerpo |
|---|---|
| `200` | `{"bloqueos": [{"id": 8, "fecha_desde": "2026-11-20", "fecha_hasta": "2026-11-26", "motivo": "reserva_externa", "detalle": "Reservada por Airbnb", "creado_por": "Marisa"}, ...]}` (o `[]`) |

`creado_por` es el nombre de quien lo cargó (el propietario o el administrador). `detalle` puede ser `null`.

### Bloquear

```
POST /unidades/bloqueos/crear
{"unidad_id": 5, "fecha_desde": "2026-11-20", "fecha_hasta": "2026-11-26", "motivo": "reserva_externa", "detalle": "Reservada por Airbnb"}
```

| Campo | Regla |
|---|---|
| `fecha_desde`, `fecha_hasta` | Primera y última noche. De hoy en adelante, la primera no posterior a la última, hasta 366 noches |
| `motivo` | Uno de la tabla de arriba |
| `detalle` | Opcional, hasta 255 caracteres. **Obligatorio si el motivo es `otro`** |

| Código | Cuerpo | Cuándo |
|---|---|---|
| `201` | `{"ok": "Bloqueaste esas fechas", "id": 8}` | Se bloqueó. |
| `409` | `{"error": "Se superpone con otro bloqueo, del 20/11/2026 al 26/11/2026"}` | Comparte al menos una noche con otro bloqueo. |
| `422` | `{"error": "Solo podés bloquear noches de hoy en adelante"}`, `{"error": "Elegí el motivo del bloqueo"}`, `{"error": "Contanos el motivo del bloqueo"}` (y uno por cada regla) | Algún dato no cumple las reglas. |

### Liberar

```
POST /unidades/bloqueos/liberar
{"unidad_id": 5, "bloqueo_id": 8}
```

Esas noches se vuelven a poder reservar. Si el bloqueo **todavía no empezó**, se borra. Si **está en curso**, se recorta hasta ayer: las noches pasadas quedan bloqueadas (historial) y se liberan las de hoy en adelante.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Liberaste esas fechas"}` | Todavía no había empezado: se borró. |
| `200` | `{"ok": "Liberamos esas fechas de hoy en adelante"}` | Estaba en curso: se recortó hasta ayer. |
| `404` | `{"error": "No encontramos ese bloqueo"}` | No existe, o es de otra unidad. |
| `409` | `{"error": "Ese bloqueo ya terminó: las noches pasadas no se liberan"}` | Todas sus noches ya pasaron. |
| `422` | `{"error": "Bloqueo inválido"}` | El `bloqueo_id` no es un entero positivo. |

## Sincronizar con Booking y Airbnb (US3.5, RF-16)

El propietario (o el administrador asignado) pega el enlace **iCal** que le da cada plataforma y las tareas frecuentes bloquean acá las noches que allá están ocupadas, para no vender dos veces la misma noche.

Los bloqueos que crea la sincronización son **de ese calendario** (`bloqueos_calendario.calendario_id` y `uid_externo`). Los que cargó una persona a mano no se tocan nunca; los del calendario, a su vez, no se liberan a mano: hay que liberar la fecha en la otra plataforma, o borrar el calendario.

Reglas de la sincronización:

- **`DTEND` es exclusivo**: un evento del 10 al 15 ocupa las noches del 10 al 14.
- Una noche que ya tiene **una reserva nuestra o cualquier otro bloqueo** no se bloquea: se cuenta como conflicto y se le avisa al propietario. Pisar una reserva propia sería cancelársela al huésped sin que nadie lo decida.
- Las **noches pasadas** no se bloquean ni se liberan, igual que en los bloqueos a mano.
- Si el calendario **no responde** o devuelve cualquier cosa, se anota el error (`ultimo_error`) y **no se borra nada**: una caída de Booking no tiene por qué liberar noches vendidas.
- Un evento que **no cambió** no se vuelve a escribir: se puede correr cada pocos minutos.
- Se leen hasta **500 eventos** por calendario y hasta **5 calendarios** por unidad.
- No se interpretan repeticiones (`RRULE`): ni Booking ni Airbnb las usan para las reservas, y adivinar mal bloquearía noches libres.

**A dónde se sale:** la dirección la escribe un usuario, así que antes de cada pedido se resuelve el dominio y se controla la IP (`App\Validacion\DireccionExterna`): no se sale a la red interna (127.0.0.1, 10/8, 169.254/16, `fd00::/8` de Railway…), la IP se le fija a curl para que no cambie entre el control y la conexión, y **las redirecciones se siguen a mano**, pasando cada salto por el mismo control. Sin eso, cualquiera con cuenta de propietario podría usar el servidor para mirar la red interna (SSRF).

El cron la corre con:

```bash
php scripts/sincronizar-calendarios.php             # todos
php scripts/sincronizar-calendarios.php --unidad=5  # los de una unidad
```

Un enlace que no anda (no responde, devuelve un error o no es un iCal) queda como **aviso** en el log y en `ultimo_error`, y el script sale con 0: lo tiene que arreglar el propietario, y no tiene sentido que el cron se marque como fallido (y mande un mail) cada 10 minutos por eso. Sale con 1 solo si falla algo nuestro, como no poder guardar los bloqueos.

### La vuelta: publicar nuestra agenda

Con lo anterior solo nos enteramos nosotros. Para que **Booking y Airbnb bloqueen las noches vendidas acá**, cada unidad tiene su **propio enlace iCal**, que el propietario pega en esas plataformas (`App\Services\ExportacionDeCalendarioService`).

```
POST /unidades/calendarios/enlace      {"unidad_id": 5}      → 201 {"ok": "…", "enlace_propio": "/calendario.ics?token=…"}
GET  /calendario.ics?token=…                                  → 200 text/calendar, o 404
```

- `POST` crea el enlace o, si ya había uno, **lo cambia** (por si se filtró): el anterior deja de andar. Lo hacen el propietario o el administrador asignado.
- `GET /calendario.ics` es **público**, porque esas plataformas no inician sesión: lo protege el token (128 bits al azar). Solo dice qué noches están ocupadas, **sin datos del huésped ni importes**.
- **Salen:** las reservas confirmadas, las pendientes con el plazo de la seña vigente y los bloqueos a mano, de hoy en adelante.
- **No salen los bloqueos que vinieron de otro calendario.** Si salieran, una reserva de Booking volvería a Booking como nuestra; al cancelarse allá, cada lado la seguiría viendo ocupada en el otro y no se liberaría nunca. Booking y Airbnb se conectan entre sí directamente.

### Por qué iCal y no webhooks

| | iCal (lo que usamos) | Webhooks / API |
|---|---|---|
| **Quién puede usarlo** | Cualquier propietario: copia y pega un enlace | Solo proveedores de conectividad aprobados por Booking o Airbnb: hace falta un acuerdo con ellos |
| **Cómo funciona** | Preguntamos nosotros cada 10 minutos (*pull*) | Nos avisan en el momento (*push*) |
| **Demora** | Nosotros: hasta unos 10 minutos. Ellos leen el nuestro cuando quieren, y puede tardar horas | Segundos |
| **Si se cae un lado** | La próxima lectura trae todo de nuevo: se corrige solo | Si se pierde un aviso hay que tener reintentos y, aparte, reconciliar |
| **Qué trae** | Solo noches ocupadas | También precios, huéspedes y pagos |

**La decisión:** Booking y Airbnb no le mandan webhooks a cualquiera, así que un endpoint nuestro quedaría esperando avisos que nunca van a llegar. iCal es lo que ofrecen a todos los anfitriones.

**El riesgo que queda:** entre que se vende una noche allá y la leemos, alguien la puede reservar acá. No se elimina con iCal: se achica (leemos cada 10 minutos, y el propietario puede tocar "Sincronizar ahora") y se detecta (la noche repetida se le avisa como **conflicto**, sin cancelarle la reserva a nadie). Dentro de HayLugar no existe: ahí la reserva traba la unidad en la base.

**Si algún día hubiera un acuerdo:** el webhook entraría como un aviso de "volvé a leer este calendario" (`SincronizacionDeCalendarios::uno`), y la lectura periódica quedaría como respaldo.

### Los calendarios de una unidad

```
GET /unidades/calendarios?id=5
```

```json
{"enlace_propio": "/calendario.ics?token=…", "calendarios": [{
  "id": 3, "nombre": "Booking", "url": "https://ical.booking.com/v1/export?t=…",
  "ultima_sincronizacion": "2026-12-01T14:10:00Z", "ultimo_error": null, "ultimo_error_en": null,
  "noches_bloqueadas": 4
}]}
```

`ultima_sincronizacion` es la última que anduvo; si la última falló, `ultimo_error` dice por qué y `ultima_sincronizacion` queda en la anterior que sí anduvo.

### Agregar

```
POST /unidades/calendarios/agregar
{"unidad_id": 5, "nombre": "Booking", "url": "https://ical.booking.com/v1/export?t=…"}
```

No lo baja en el momento: lo sincroniza el cron en los próximos minutos, o el propietario con "Sincronizar ahora".

| Código | Cuerpo | Cuándo |
|---|---|---|
| `201` | `{"ok": "Agregamos el calendario: …", "calendario": {…}}` | |
| `409` | `{"error": "Ese calendario ya está cargado en esta unidad"}` | Mismo enlace, misma unidad. |
| `409` | `{"error": "Esta unidad ya tiene 5 calendarios: borrá uno para agregar otro"}` | |
| `422` | `{"error": "El enlace tiene que ser la dirección http o https del calendario que te da la otra plataforma"}` | No es `http`/`https`, o apunta a `localhost` o a una IP privada: el servidor es el que va a pedir esa dirección. |
| `422` | `{"error": "Poné un nombre para el calendario, de hasta 60 caracteres"}` | |

### Borrar

```
POST /unidades/calendarios/borrar
{"calendario_id": 3}
```

Se van con él **las noches que había bloqueado**: son suyas y sin el calendario no se pueden volver a sincronizar. Responde `200` `{"ok": "Borramos el calendario y las noches que había bloqueado"}`, o `404` si no existe o es de otra unidad.

### Sincronizar ahora

```
POST /unidades/calendarios/sincronizar
{"unidad_id": 5}            # todos los de la unidad
{"calendario_id": 3}        # uno solo
```

```json
{"ok": "Se bloquearon 2 períodos, se liberó 1",
 "resultados": [{"id": 3, "nombre": "Booking", "unidad_id": 5, "bloqueadas": 2, "liberadas": 1,
                 "conflictos": [{"desde": "2027-03-10", "hasta": "2027-03-14", "motivo": "reserva"}],
                 "error": null, "error_del_enlace": false}]}
```

`conflictos` son los períodos que **no** se bloquearon porque esas noches ya estaban ocupadas acá (`motivo`: `reserva` o `bloqueo`): es lo que el propietario tiene que mirar, porque significa que la misma noche está vendida en los dos lados. `error` no es `null` cuando ese calendario no se pudo sincronizar; `error_del_enlace` es `true` si el problema es el enlace (no responde o no es un iCal), que lo arregla el propietario, y `false` si falló algo nuestro.
