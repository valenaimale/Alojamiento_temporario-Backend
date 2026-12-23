# API: notificaciones en la app (la campanita)

Avisos para cada usuario dentro de la app: una reserva nueva, una cancelación (también la automática por saldo vencido), una devolución, un recordatorio del saldo, una liquidación pagada. Los mails siguen saliendo igual: la campanita es lo mismo, adentro de la app. Las convenciones generales están en el [`Readme.md`](../../Readme.md), sección "API: rutas y contratos".

## De dónde salen

De los **eventos** del negocio ([actividad.md](actividad.md)). Cada vez que se anota un evento, `App\Validacion\Notificaciones::porEvento` decide a quién le interesa y qué decirle:

- **A quien hizo la acción no se le avisa:** ya lo vio en pantalla. Si el huésped cancela, le llega al propietario; si la cancela el sistema por saldo vencido, les llega a los dos.
- **Excepción: la plata del huésped.** Su propia cancelación ("Cancelaste tu reserva…", con cuánto se retiene y cuánto se devuelve) y la devolución confirmada le llegan siempre, aunque las haya provocado él, igual que el mail.
- **Misma transacción que el evento:** si la operación se vuelve atrás, no queda ningún aviso.
- **El texto se guarda hecho:** dice lo que pasó aunque la reserva cambie después.
- Si las notificaciones fallan, el evento y la operación siguen igual (queda un aviso en los logs).

| Evento | Huésped | Propietario y administrador |
|---|---|---|
| Seña pagada | — (lo hizo él) | "Nueva reserva en …" |
| Saldo pagado, extensión, cambio de fechas | — | Sí |
| Cancelada (por el huésped o el propietario) | Siempre: "Cancelaste tu reserva…" (retención y devolución) o, si la canceló el propietario, con el motivo | Si no la canceló él |
| **Cancelada por saldo vencido** | "Cancelamos tu reserva…" y cuánto se le devuelve | Sí |
| Vencida sin seña | Sí | — |
| No-show | Sí | Sí |
| Recordatorio del saldo | "Pagá el saldo… tenés hasta el …" | — |
| Devolución confirmada / demorada | Sí (la confirmada, también si canceló él) | — |
| Excepción del propietario (`reserva.excepcion_dada`) | "El propietario te devuelve $ X más…" con el **total** devuelto (política + excepción) | — |
| Liquidación generada | — | Propietario |
| Liquidación pagada | Si tenía una excepción: "Te devolvimos $ X más" (ya le llegó) | Propietario (liquidación) y administrador (comisión) |
| Sincronización con conflictos | — | Propietario |

`enlace` es la pantalla del front, desde `vistas/`: el huésped va a `reservas/mis-reservas.html`; el propietario y el administrador, a las reservas de la unidad (`unidades/disponibilidad-unidad.html?id=…`) o a sus liquidaciones.

**Cuánto duran:** la tarea diaria (`borrar-registros-vencidos.php`) borra las leídas de más de 90 días y todas las de más de un año.

**Por qué el front pregunta cada minuto (y no WebSockets):** el back es PHP sin un proceso que quede escuchando, con dos réplicas en Railway. Preguntar `GET /notificaciones/sin-leer` cada 60 segundos (solo con la pestaña visible) es una consulta chica con índice, no necesita infraestructura nueva y un aviso de hasta un minuto de demora alcanza para reservas.

## Rutas

Cualquier rol con sesión; cada uno ve y marca solo las suyas. Sin sesión: 401.

### `GET /notificaciones`

Las últimas 20, de la más nueva a la más vieja, y cuántas hay sin leer (de todas).

```json
{
  "notificaciones": [
    {
      "id": 31,
      "creada_en": "2026-12-11T12:00:03Z",
      "titulo": "Cancelamos tu reserva en Brisa de Ajó",
      "mensaje": "Del 20/12/2026 al 23/12/2026. No se pagó el saldo a tiempo. Te devolvemos $ 12.600,00.",
      "enlace": "reservas/mis-reservas.html",
      "reserva_id": 47,
      "leida": false
    }
  ],
  "sin_leer": 1
}
```

### `GET /notificaciones/sin-leer`

Solo el número, para el globito: `{"sin_leer": 3}`.

### `POST /notificaciones/leer`

- `{"id": 31}`: marca esa como leída. La de otro usuario: **404** `{"error": "No encontramos esa notificación"}`.
- `{}`: marca todas.

Responde `{"ok": "Listo", "sin_leer": 0}`.
