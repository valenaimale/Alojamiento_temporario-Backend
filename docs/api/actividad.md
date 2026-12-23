# API: registro de eventos (Actividad del backoffice)

Quién hizo qué y cuándo en la plataforma: reservas, pagos, cancelaciones (también las automáticas), devoluciones, liquidaciones, cuentas y publicación de unidades. Lo ve el backoffice en la pantalla **Actividad**. Las convenciones generales están en el [`Readme.md`](../../Readme.md), sección "API: rutas y contratos".

## Logs técnicos y eventos: dos cosas distintas

| | Logs técnicos (`App\Log\Log`) | Eventos (`App\Log\Evento`) |
|---|---|---|
| Para qué | Errores y fallas, para los programadores | La historia del negocio: quién hizo qué |
| Dónde | La salida de errores → logs de Railway | Tabla `eventos` de la base |
| Cuánto duran | Lo que guarde Railway | Un año (la tarea diaria borra los más viejos) |
| Quién los ve | Los programadores, en Railway | El backoffice, en **Actividad** |

Los dos comparten el `request_id`: desde un evento se encuentran en Railway las líneas técnicas de esa misma petición (también va en el header `X-Request-Id` de cada respuesta).

## Cómo se anota un evento

```php
Evento::registrar('reserva.cancelada', ['reserva_id' => 47, 'usuario_id' => 12], ['retencion' => '15000.00']);
```

- **Quién lo hizo** sale solo: el usuario de la sesión (con su rol); `sistema` si corre un cron (por consola); `anonimo` si es una petición sin sesión (un inicio de sesión fallido).
- **Dentro de la transacción:** si la operación tiene una transacción abierta, el evento se escribe en ella. Si la operación se vuelve atrás, el evento también: nunca queda un evento de algo que no pasó.
- **Nunca rompe la operación:** si el evento no se puede escribir, queda un aviso en los logs y el usuario sigue como si nada.
- **Nunca se guardan** contraseñas, tokens, claves ni el DNI. En un inicio de sesión fallido con un mail que no tiene cuenta, no se guarda el mail escrito.
- La tabla **no tiene claves foráneas** a propósito: es un historial, así que si se borra una reserva de prueba el evento queda (y no impide el borrado).

## Tipos de evento

| Tipo | Cuándo | Quién aparece |
|---|---|---|
| `cuenta.creada` | Se abre el enlace del registro, o primera entrada con Google | Anónimo (todavía no tenía sesión) |
| `cuenta.inicio_sesion` | Entra con contraseña o con Google | El usuario |
| `cuenta.inicio_sesion_fallido` | Contraseña incorrecta, mail sin cuenta o cuenta deshabilitada | Anónimo |
| `cuenta.deshabilitada` / `cuenta.reactivada` | El backoffice cambia el estado de una cuenta | El backoffice |
| `reserva.creada` | Una reserva nueva (también cada unidad de una grupal, con `grupo_id`) | El huésped |
| `reserva.sena_pagada` / `reserva.saldo_pagado` | Pago confirmado | El huésped |
| `reserva.pago_fallido` | La transacción no pagó lo que tenía que pagar | El huésped |
| `reserva.extension_pagada` | Se pagó una extensión (anotado en la reserva que extiende) | El huésped |
| `reserva.fechas_cambiadas` | Se aplicó un cambio de fechas | El huésped |
| `reserva.expirada` | Venció el plazo de la seña | Sistema (o el huésped, si intentó pagar tarde) |
| `reserva.cancelada` | La cancela el huésped o el propietario (`detalle.por`) | Quien la canceló |
| `reserva.cancelada_por_saldo_vencido` | Cancelación automática por no pagar el saldo | **Sistema** |
| `reserva.no_show` | El huésped no se presentó | Sistema |
| `reserva.excepcion_dada` | El propietario devuelve parte de lo retenido (`detalle.excepcion`, `detalle.devuelto_antes`) | El propietario |
| `devolucion.enviada` / `devolucion.confirmada` | La devolución salió / se confirmó en la red | Quien canceló, o sistema (reintento) |
| `devolucion.demorada` | La red falló: la reintenta la tarea frecuente | Quien canceló |
| `liquidacion.generada` / `liquidacion.pagada` | Liquidación de una estadía | El backoffice o sistema (cron) |
| `unidad.publicada` / `unidad.pausada` | El propietario publica o pausa | El propietario |
| `calendario.sincronizado` | La sincronización con Booking/Airbnb bloqueó o liberó noches (solo si cambió algo) | Sistema |

La lista con los textos está en `Evento::TIPOS`.

De cada evento salen también las notificaciones de la campanita: ver [notificaciones.md](notificaciones.md). La tarea diaria de recordatorios del saldo anota `reserva.recordatorio_saldo` (Sistema) por cada recordatorio que manda.

## `GET /backoffice/actividad`

Solo el rol `backoffice` (sin sesión 401, otro rol 403). Todos los parámetros son opcionales:

| Parámetro | Qué filtra |
|---|---|
| `tipo` | Un tipo de la tabla de arriba (si no existe, se ignora) |
| `usuario_id` | Lo que hizo ese usuario **y** lo que le pasó (por ejemplo, la cancelación automática de su reserva) |
| `reserva_id` | La historia de una reserva |
| `desde`, `hasta` | Días `AAAA-MM-DD` de Argentina, los dos incluidos |
| `pagina` | De a 30, del más nuevo al más viejo |

**200:**

```json
{
  "eventos": [
    {
      "id": 812,
      "creado_en": "2026-12-11T12:00:03Z",
      "tipo": "reserva.cancelada_por_saldo_vencido",
      "titulo": "Cancelada por saldo vencido",
      "actor": null,
      "actor_rol": "sistema",
      "usuario": {"id": 12, "nombre": "Ana Huésped", "mail": "ana@ejemplo.com"},
      "reserva_id": 47,
      "unidad": {"id": 7, "nombre": "Brisa de Ajó"},
      "detalle": {"por": "plataforma", "limite_saldo": "2026-12-10", "retencion": "15000.00", "devolucion": "0.00"},
      "request_id": null
    }
  ],
  "pagina": 1,
  "por_pagina": 30,
  "total": 1,
  "tipos": [{"tipo": "cuenta.creada", "titulo": "Cuenta creada"}]
}
```

- `actor` es `null` cuando lo hizo el sistema (un cron) o alguien sin sesión; `actor_rol` dice cuál.
- `unidad` sale del evento o, si no la tiene, de su reserva.
- `request_id` es `null` en lo que hizo un cron (no hay petición).

**422:** `{"error": "Elegí una fecha válida"}` o `{"error": "La fecha \"desde\" tiene que ser anterior o igual a \"hasta\""}`.
