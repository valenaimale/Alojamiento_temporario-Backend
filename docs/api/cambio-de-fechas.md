# Cambiar las fechas de una reserva (RF-27, L2-17 y L2-66)

> **Estado (20/11): contrato publicado, back en desarrollo** (rama `modificar-fechas`, Fede). Lo que sigue es lo que reciben y responden los endpoints, para que el front (Justino) arranque sin esperar el back. Si algo cambia al implementarlo, se avisa en el grupo y se corrige acá.

Antes del día del ingreso, el huésped puede cambiar las fechas de una reserva **confirmada** desde Mis reservas. Es un solo flujo con tres casos, que el back reconoce solo por las fechas nuevas:

| Caso | Fechas nuevas | Qué pasa con la plata |
|---|---|---|
| **Extender** (`extender`) | Mismo ingreso, salida más tarde | Paga las noches que suma. |
| **Reducir** (`reducir`) | Dentro de las fechas actuales, con menos noches | Cancelación parcial de las noches que libera: se retiene el % de la política sobre la parte de la seña de esas noches (L2-17). |
| **Correr** (`correr`) | Cualquier otro cambio (puede cambiar también la cantidad de noches) | Si el total sube, paga la diferencia. Si baja, se le devuelve la diferencia, sin retención (L2-66). |

Reglas para los tres:

- Solo el **huésped de la reserva**, con la reserva **`confirmada`** (seña pagada) y **antes del día del ingreso**. Una extensión de una estadía en curso sigue siendo `POST /reservas/extender` (#70).
- Las noches nuevas tienen que estar **libres** (las de la propia reserva cuentan como libres), **con precio** y cumplir el **mínimo de noches** de la temporada. Las personas no cambian.
- El total nuevo se calcula como al reservar: precio de cada noche y descuento por estadía larga sobre la **estadía completa** (#69).
- Se recalcula la **fecha de cobro**: `dias_cobro_saldo` antes del nuevo ingreso (o hoy). Con ella cambian los tramos de la política de cancelación y el plazo del saldo (#75).
- Una **unidad de una reserva grupal** se cambia sola, como una reserva común (#80).
- Solo puede haber **un cambio esperando el pago** por reserva.
- Cada cambio queda registrado en la tabla **`cambios_de_fecha`**: fechas anteriores y nuevas, total anterior y nuevo, la diferencia, la retención y la devolución.

## Cuándo se paga algo en el momento

Si el total sube, el back decide si la diferencia se suma al saldo o se paga ya:

- **Se suma al saldo** si el saldo todavía no está pagado y la nueva fecha de cobro es posterior a hoy. El cambio se aplica enseguida (`200`) y el huésped paga todo junto con el saldo.
- **Se paga ya** si el saldo ya estaba pagado (o pagó el total al reservar), o si la nueva fecha de cobro ya llegó (cambia a 5 días o menos del ingreso). En ese caso se paga **todo lo que falta**: la diferencia más el saldo pendiente.

Pagar ya funciona como la extensión. Se crea una **reserva de pago vinculada** (`cambio_de_reserva_id` = la original, sin `grupo_id`) por el importe a pagar, con `porcentaje_sena` 100. Nace **pendiente** y guarda las noches nuevas durante el mismo plazo que una seña (10 minutos, #74). Se paga con `GET /pagos/sena?reserva_id=<id de la reserva de pago>` y `POST /pagos/confirmar` (ver [pagos](pagos.md)), igual que una extensión.

- Al confirmarse el pago, la reserva original **pasa a las fechas nuevas** y el cambio queda `aplicado`.
- Si no se paga a tiempo, la reserva de pago **expira**, el cambio queda `vencido` y la reserva original sigue **como estaba**.

La reserva de pago **no aparece como reserva suelta** en Mis reservas, la agenda, el calendario ni las estadísticas: viene dentro de la original, en `cambio_pendiente`. Se **liquida con el ingreso** de la original.

Si el total baja (correr, o reducir), primero se descuenta del **saldo pendiente**. Solo si lo ya pagado supera el total nuevo, se le **devuelve la diferencia** a su billetera con `devolver` del contrato, como en una cancelación (con la misma devolución pendiente si la red falla).

## Cotizar

```
GET /reservas/cambio-fechas?reserva_id=12&ingreso=2026-12-08&egreso=2026-12-12
```

No guarda nada. Es lo que el front muestra antes de confirmar.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | Ver abajo | El cambio se puede hacer. |
| `404` | `{"error": "No encontramos esa reserva"}` | No existe o es de otro huésped. |
| `409` | `{"error": "Solo se pueden cambiar las fechas de una reserva confirmada"}`, `{"error": "Las fechas se cambian hasta el día anterior al ingreso"}`, `{"error": "Esas son las fechas que ya tenés"}`, `{"error": "Hay noches ocupadas en esas fechas"}`, `{"error": "Hay noches sin precio en esas fechas"}`, `{"error": "Mínimo 3 noches en temporada alta"}` o `{"error": "Ya tenés un cambio de fechas esperando el pago"}` | |
| `422` | `{"error": "..."}` | Fechas inválidas: los mismos mensajes que al buscar (formato, egreso después del ingreso, ingreso desde hoy). |

```json
{
  "reserva_id": 12,
  "tipo": "correr",
  "anterior": {"ingreso": "2026-12-05", "egreso": "2026-12-10", "noches": 5, "importe_total": "350000.00", "fecha_cobro": "2026-11-30"},
  "nuevo":    {"ingreso": "2026-12-08", "egreso": "2026-12-12", "noches": 4, "importe_sin_descuento": "320000.00", "porcentaje_descuento": null,
               "importe_total": "320000.00", "fecha_cobro": "2026-12-03"},
  "diferencia": "-30000.00",
  "pagado": "70000.00",
  "retencion": "0.00",
  "a_pagar_ahora": "0.00",
  "devolucion": "0.00",
  "saldo_nuevo": "250000.00",
  "se_paga_ahora": false
}
```

| Campo | Qué es |
|---|---|
| `tipo` | `extender`, `reducir` o `correr`. |
| `anterior` / `nuevo` | Las fechas, las noches, el total y la fecha de cobro, antes y después. `nuevo` trae además el descuento por estadía larga (`porcentaje_descuento` en `null` si no hay). |
| `diferencia` | `nuevo.importe_total − anterior.importe_total`. Negativa si baja. |
| `pagado` | Lo que el huésped ya pagó de esta reserva (seña y saldo confirmados). |
| `retencion` | Solo al **reducir**: lo que se queda el propietario por las noches liberadas, con el tramo de la política según los días hasta la fecha de cobro **actual**. En los otros casos, `"0.00"`. |
| `a_pagar_ahora` | Lo que hay que pagar en el momento, en la reserva de pago (`"0.00"` si no hay que pagar nada ya). |
| `devolucion` | Lo que se le devuelve a la billetera (`"0.00"` si nada). |
| `saldo_nuevo` | El saldo que le queda después del cambio (`"0.00"` si no queda). |
| `se_paga_ahora` | `true` si confirmar crea una reserva de pago (`a_pagar_ahora` > 0). |

Cómo sale la cuenta, con `total_a_cubrir = nuevo.importe_total + retencion`:

- si `pagado` ≥ `total_a_cubrir`: `devolucion = pagado − total_a_cubrir`, `saldo_nuevo = 0`;
- si no, lo que falta (`total_a_cubrir − pagado`) va a `saldo_nuevo`, o a `a_pagar_ahora` si **se paga ya** (ver arriba).

La retención al reducir es `porcentaje del tramo × seña × (total de las noches liberadas / total anterior)`. Por ejemplo: seña de $70.000 de un total de $350.000, se liberan noches por $70.000 (la quinta parte), y está en el tramo de 50 %. Entonces se retienen 50 % × $70.000 × 1/5 = **$7.000**.

## Confirmar

```
POST /reservas/cambio-fechas
{"reserva_id": 12, "ingreso": "2026-12-08", "egreso": "2026-12-12"}
```

Vuelve a calcular todo (no confía en la cotización) y lo aplica.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Cambiaste las fechas: tu estadía es del 08/12/2026 al 12/12/2026", "cambio": {"id": 4, "estado": "aplicado", "tipo": "correr", ...los campos de la cotización...}, "devolucion": {"estado": "confirmada", "tx_hash": "0x…"} o null}` | No había que pagar nada en el momento: el cambio ya está aplicado. Si hubo devolución, `devolucion.estado` puede ser `pendiente` (la reintenta la tarea frecuente, como en una cancelación). |
| `201` | `{"ok": "Pagá la diferencia antes de las 17:15 para confirmar el cambio", "cambio": {"id": 4, "estado": "pendiente_pago", ...}, "reserva_pago": {"id": 33, "importe_total": "60000.00", "vence_en": "2026-11-21T20:15:00Z"}}` | Hay que pagar ya. El front va a `pagar.html?reserva_id=33&tipo=sena`. |
| `404` / `409` / `422` | Los mismos de cotizar. | |

Mails: al aplicarse el cambio, al huésped (fechas nuevas, lo pagado o devuelto) y al propietario (las fechas nuevas).

## En Mis reservas

`GET /reservas/mias` suma a cada reserva:

| Campo | Qué es |
|---|---|
| `puede_cambiar_fechas` | `true` si se puede pedir un cambio (confirmada, antes del día del ingreso, sin un cambio esperando el pago, y no es una extensión). |
| `cambio_pendiente` | `null`, o `{"id": 4, "ingreso": "2026-12-08", "egreso": "2026-12-12", "reserva_pago_id": 33, "a_pagar": "60000.00", "vence_en": "2026-11-21T20:15:00Z"}` mientras se espera el pago. El front muestra "Pagar el cambio" → `pagar.html?reserva_id=33&tipo=sena`. |
| `cambios_de_fecha` | Los cambios aplicados, del más viejo al más nuevo: `[{"id": 4, "tipo": "correr", "ingreso_anterior": "2026-12-05", "egreso_anterior": "2026-12-10", "ingreso_nuevo": "2026-12-08", "egreso_nuevo": "2026-12-12", "diferencia": "-30000.00", "retencion": "0.00", "devolucion": "0.00", "aplicado_en": "2026-11-20T18:30:00Z"}]`. |

La reserva de pago **no** viene como una reserva más en la lista.

## La tabla `cambios_de_fecha`

| Columna | Qué guarda |
|---|---|
| `id`, `reserva_id` | El cambio y la reserva que cambia. |
| `tipo` | `extender`, `reducir` o `correr`. |
| `ingreso_anterior`, `egreso_anterior`, `ingreso_nuevo`, `egreso_nuevo` | Las fechas. |
| `importe_anterior`, `importe_nuevo`, `diferencia`, `retencion`, `devolucion`, `a_pagar` | La plata, en pesos. |
| `reserva_pago_id` | La reserva de pago vinculada, o `NULL` si no hubo que pagar en el momento. |
| `estado` | `pendiente_pago`, `aplicado` o `vencido`. |
| `creado_en`, `aplicado_en` | En UTC. |

Las reservas suman `cambio_de_reserva_id` (la reserva de pago apunta a la original).

## Qué no cambia

- **El contrato.** La diferencia se paga con `pagarSena` de la reserva de pago, y las devoluciones salen con `devolver`, como en una cancelación (#72).
- **La liquidación.** Se hace con el ingreso de la original, e incluye lo pagado en sus reservas de pago.
- **Extender con la estadía en curso** sigue siendo `POST /reservas/extender` (#70).
