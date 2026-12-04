# Cambiar las fechas de una reserva (RF-27, L2-17 y L2-66)

> **Estado (30/11): implementado** (rama `modificar-fechas`, Fede; `validacion/CambioDeFechas.php`). Cambió una cosa respecto del contrato del 20/11: **un cambio nunca devuelve plata** (decisión #81). Si lo ya pagado supera lo que cuesta la reserva con las fechas nuevas, responde 409. `devolucion` sigue en la respuesta, siempre en `"0.00"`, así el front no cambia.

Antes del día del ingreso, el huésped puede cambiar las fechas de una reserva **confirmada** desde Mis reservas. Es un solo flujo con tres casos, que el back reconoce solo por las fechas nuevas:

| Caso | Fechas nuevas | Qué pasa con la plata |
|---|---|---|
| **Extender** (`extender`) | Mismo ingreso, salida más tarde | Paga las noches que suma. |
| **Reducir** (`reducir`) | Dentro de las fechas actuales, con menos noches | El total baja y se descuenta del saldo, con la retención de la política (ver abajo). |
| **Correr** (`correr`) | Cualquier otro cambio (puede cambiar también la cantidad de noches) | Si el total sube, paga la diferencia. Si baja, se descuenta del saldo. Si además quedan menos noches, lleva la misma retención que reducir. |

**La retención depende de la cantidad de noches, no del caso** (decisión #84): si la estadía queda con menos noches que antes, se aplica la política de cancelación sobre la seña entera. Con las mismas noches o más, es solo un cambio de precio.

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

La reserva de pago **no aparece como reserva suelta** en Mis reservas, la agenda, el calendario ni las estadísticas: viene dentro de la original, en `cambio_pendiente`. Se **liquida con el ingreso** de la original. Si la original se cancela o es un no-show, la reserva de pago la sigue (decisión #82). Mientras el cambio espera el pago, el saldo de la original no se paga suelto: el cambio ya lo incluye (#83).

Si el total baja (correr, o reducir), se descuenta del **saldo pendiente**. Si lo ya pagado supera lo que cuesta la reserva con las fechas nuevas (el total nuevo más la retención), el cambio **no se hace** (409, decisión #81): devolver la diferencia gastaría la única devolución que el contrato permite por reserva. Pasa con el saldo ya pagado.

## Cotizar

```
GET /reservas/cambio-fechas?reserva_id=12&ingreso=2026-12-08&egreso=2026-12-12
```

No guarda nada. Es lo que el front muestra antes de confirmar.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | Ver abajo | El cambio se puede hacer. |
| `404` | `{"error": "No encontramos esa reserva"}` | No existe o es de otro huésped. |
| `409` | `{"error": "Solo se pueden cambiar las fechas de una reserva confirmada"}`, `{"error": "Las fechas se cambian hasta el día anterior al ingreso"}`, `{"error": "Esas son las fechas que ya tenés"}`, `{"error": "Hay noches ocupadas en esas fechas"}`, `{"error": "Hay noches sin precio en esas fechas"}`, `{"error": "Mínimo 3 noches en temporada alta"}`, `{"error": "Ya tenés un cambio de fechas esperando el pago"}`, `{"error": "Las fechas se cambian en la reserva original"}` (una extensión) o `{"error": "Ya pagaste más de lo que cuesta la reserva con esas fechas: el cambio no puede bajar el total por debajo de lo pagado"}` (#81) | |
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
| `retencion` | Solo si la estadía queda con **menos noches** (#84): el % del tramo de la política sobre la seña, según los días hasta la fecha de cobro **actual**, con el tope de lo que se ahorra. Si no, `"0.00"`. |
| `a_pagar_ahora` | Lo que hay que pagar en el momento, en la reserva de pago (`"0.00"` si no hay que pagar nada ya). |
| `devolucion` | Lo que se le devuelve a la billetera (`"0.00"` si nada). |
| `saldo_nuevo` | El saldo que le queda después del cambio (`"0.00"` si no queda). |
| `se_paga_ahora` | `true` si confirmar crea una reserva de pago (`a_pagar_ahora` > 0). |

Cómo sale la cuenta, con `total_a_cubrir = nuevo.importe_total + retencion`:

- si `pagado` ≥ `total_a_cubrir`: `devolucion = pagado − total_a_cubrir`, `saldo_nuevo = 0`;
- si no, lo que falta (`total_a_cubrir − pagado`) va a `saldo_nuevo`, o a `a_pagar_ahora` si **se paga ya** (ver arriba).

Con menos noches, la retención es `porcentaje del tramo × seña`, como en una cancelación, **con un tope**: nunca más que lo que se ahorra (`total anterior − total nuevo`), así acortar nunca cuesta más que no acortar. El tramo es el de hoy, según los días hasta la fecha de cobro **actual**. Con el saldo pagado no se puede acortar (#81).

Ejemplos con una seña de $70.000 de un total de $350.000 (5 noches a $70.000):

| Cambio | Tramo | Retención | Total a cubrir | Saldo nuevo |
|---|---|---|---|---|
| Acorta a 4 noches ($280.000) | 50 % | 50 % × $70.000 = **$35.000** (se ahorra $70.000) | $315.000 | $245.000 |
| Acorta a 4 noches ($280.000) | 100 % | $70.000, el tope (lo que se ahorra) | $350.000 | $280.000: lo mismo que antes |
| Mueve las 5 noches a fechas de $320.000 | — | $0: mismas noches | $320.000 | $250.000 |

## Confirmar

```
POST /reservas/cambio-fechas
{"reserva_id": 12, "ingreso": "2026-12-08", "egreso": "2026-12-12"}
```

Vuelve a calcular todo (no confía en la cotización) y lo aplica.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Cambiaste las fechas: tu estadía es del 08/12/2026 al 12/12/2026", "cambio": {"id": 4, "estado": "aplicado", "tipo": "correr", ...los campos de la cotización...}, "devolucion": null}` | No había que pagar nada en el momento: el cambio ya está aplicado. `devolucion` es siempre `null` (#81). |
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

- **El contrato.** La diferencia se paga con `pagarSena` de la reserva de pago. Un cambio no llama a `devolver` (#81).
- **La liquidación.** Se hace con el ingreso de la original: la original y cada reserva de pago se liquidan por separado, cada una con lo que tiene en el contrato (#82).
- **Extender con la estadía en curso** sigue siendo `POST /reservas/extender` (#70).
