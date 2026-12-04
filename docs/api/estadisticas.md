# API: estadísticas de una unidad (RF-12)

Qué tan bien le fue a una unidad en un **período**, elegido por fechas o por una de sus temporadas: **ocupación**, **tarifa promedio**, **estadía promedio**, **cancelaciones por tramo** y **huéspedes recurrentes**. Son datos **calculados** sobre las reservas: no hay tabla que los guarde (decisión 10 de `modelo-de-datos.md`). Las convenciones generales (URL base, formato de los errores, sesiones) están en el `Readme.md`, sección "API: rutas y contratos".

La ve el **propietario** de la unidad y el **administrador asignado**, que es quien la gestiona. Necesita sesión iniciada.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `401` | `{"error": "No hay sesión iniciada"}` | No hay sesión, o expiró. |
| `404` | `{"error": "No encontramos esa unidad"}` | La unidad no existe, o no es suya. |
| `404` | `{"error": "No encontramos esa temporada"}` | La temporada no existe, o es de otra unidad. |
| `422` | `{"error": "Elegí las fechas desde y hasta"}` | Vino una sola de las dos fechas, o alguna no es una fecha real (`AAAA-MM-DD`). |
| `422` | `{"error": "La fecha hasta no puede ser anterior a la fecha desde"}` | Las fechas están al revés. |
| `422` | `{"error": "El período puede ser de hasta dos años"}` | Más de 731 noches. |
| `422` | `{"error": "Unidad inválida"}` | Falta `id`, o no es un entero positivo. |

## Ver las estadísticas

```
GET /unidades/estadisticas?id=5&desde=2026-12-01&hasta=2027-03-01
GET /unidades/estadisticas?id=5&temporada_id=3
```

El período se elige de una de estas formas (en este orden de prioridad):

| Parámetros | Período |
|---|---|
| `desde` y `hasta` | De la noche `desde` a la noche `hasta`, **las dos incluidas**. Si coinciden con las fechas de una temporada, `temporada` dice cuál. |
| `temporada_id` | Las fechas de esa temporada. |
| Ninguno | La temporada **en curso**; si ninguna lo está, la última que ya empezó, y si todas son futuras, la más próxima. Si la unidad **no tiene temporadas**, las **últimas 30 noches**. |

Así una unidad sin temporadas también tiene estadísticas y se puede comparar con otra.

```json
{
  "unidad": {"id": 5, "nombre": "Cabaña del Lago"},
  "temporadas": [{"id": 3, "nombre": "alta", "fecha_inicio": "2027-01-01", "fecha_fin": "2027-02-19"}],
  "periodo": {"desde": "2027-01-01", "hasta": "2027-02-19"},
  "temporada": {"id": 3, "nombre": "alta", "fecha_inicio": "2027-01-01", "fecha_fin": "2027-02-19"},
  "estadisticas": {
    "noches_disponibles": 50,
    "noches_ocupadas": 39,
    "noches_por_venir": 0,
    "noches_reservadas_por_venir": 0,
    "ocupacion": "78.0",
    "tarifa_promedio": "81400.00",
    "estadia_promedio": "4.2",
    "reservas": 10,
    "cancelaciones": {"mas_de_30": 1, "de_15_a_30": 2, "menos_de_15": 0, "otras": 0},
    "huespedes_recurrentes": 3,
    "hay_datos": true
  }
}
```

`periodo` son las fechas que se midieron (las pedidas o las elegidas por defecto). `temporada` es `null` si el período no es el de ninguna temporada. `temporadas` viene de la más nueva a la más vieja: el front las ofrece como atajo para completar las fechas.

**Comparar dos unidades** (lo que pidió Marisa) es esta misma ruta pedida **dos veces**, una por unidad, con el **mismo período**. No hay un endpoint aparte.

## Cuando no hay movimiento

Si en el período no hubo ni una reserva ni una cancelación, `hay_datos` es `false` y los números vienen en cero. El front muestra *"Todavía no hay datos de esta temporada"* (el texto exacto lo pide el documento) si el período es una temporada, y *"Todavía no hay datos en estas fechas"* si no.

## Cómo se cuenta cada número

- **Ocupación** = noches ocupadas ÷ noches de la temporada. Ocupan solo las reservas `confirmada` y `finalizada`: una `pendiente` todavía puede expirar, una `cancelada` no ocupó nada y en un `no_show` (decisión #67) el huésped nunca llegó.
- Si el período **está en curso**, el denominador llega **hasta anoche** y no hasta su última noche: si no, todo período empezado daría una ocupación falsamente baja.
- Las noches que **todavía no pasaron** se informan aparte: `noches_por_venir` (cuántas quedan) y `noches_reservadas_por_venir` (cuántas ya tienen una reserva confirmada). En un período que mira hacia adelante es lo único que dice algo.
- **Ocupación y tarifa promedio se cuentan noche por noche**: una reserva que empieza en temporada baja y termina en alta le aporta a cada una las noches que le tocan. La tarifa promedio es el precio **de la noche**, no el de la reserva.
- **Estadía promedio, cancelaciones y `reservas`** cuentan la reserva **entera** en la temporada donde **empieza**: son propiedades de la reserva, no de cada noche.
- Una **extensión** (`reservas.extiende_reserva_id`, decisión #70) no es una reserva aparte: sus noches alargan la estadía de la reserva que extiende.
- **Huéspedes recurrentes** es el **histórico de la unidad**, no de la temporada: un huésped es recurrente porque volvió, y bien puede haber vuelto en otra temporada.
- El **tramo de una cancelación** se mide contra `fecha_cobro`, con los mismos cortes que la devolución que se le hizo al huésped (más de 30 días, de 15 a 30, menos de 15): si se midiera contra `fecha_ingreso`, la estadística diría una cosa y la plata devuelta otra. Las cancelaciones **del propietario o de la plataforma** van aparte, en `otras`: no hubo retención por política, se devolvió todo (decisión #63).
