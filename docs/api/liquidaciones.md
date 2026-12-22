# API: liquidaciones y comisiones (RF-09, RF-13, RF-19)

El reparto del dinero de cada estadía: lo que le queda al propietario, la comisión de la plataforma y la del administrador, con el **comprobante sin valor fiscal** de cada uno (RN-25). Es lo que le toca al Rol 4 en el plan de la entrega del 80 %. Las convenciones generales están en el `Readme.md`.

## La cuenta

Todo está en `validacion/Liquidacion.php`, en un solo método que no toca la base (`Liquidacion::calcular`), así que se puede probar sin servidor: `tests/Unitarios/LiquidacionTest.php`.

La regla es **RN-24**. **El 22/12/2026 el grupo la cambió:** las comisiones de la plataforma y del administrador se calculan **siempre sobre el total cobrado** al huésped, discrimine IVA el propietario o no. El IVA (el 21 % incluido en el precio) es un **dato para el propietario**, que es quien lo paga: sale de su parte y no achica las comisiones. La regla original del contador calculaba las comisiones sobre el neto sin IVA; las liquidaciones generadas antes del cambio conservan esa base.

Con $425.000 cobrados, el 7,5 % de la plataforma y el 10 % del administrador:

| Concepto | Discrimina IVA | No discrimina |
|---|---|---|
| Importe cobrado al huésped | $425.000,00 | $425.000,00 |
| Base de comisiones (el total) | $425.000,00 | $425.000,00 |
| Comisión de la plataforma (7,5 %) | −$31.875,00 | −$31.875,00 |
| Comisión del administrador (10 %) | −$42.500,00 | −$42.500,00 |
| **Importe para el propietario** | **$350.625,00** | **$350.625,00** |
| IVA incluido en su importe (21 %), lo paga él | $73.760,33 | — |

Los importes se calculan **en centavos enteros**, nunca en coma flotante, porque tienen que cerrar al centavo (RNF-22). Los porcentajes se tratan igual, en centésimas de punto: el 7,5 % es 750. Los dos invariantes los garantiza además la base con un `CHECK`:

- `base_comisiones <= importe_cobrado` e `importe_iva <= importe_cobrado` (antes del 22/12 era `base_comisiones + importe_iva = importe_cobrado`; lo cambió la migración `20261222200000_comisiones_sobre_el_total.php`)
- `importe_propietario = importe_cobrado - comision_plataforma - comision_administrador`

El IVA y la comisión de la plataforma salen de `parametros` (`iva` = 21, `comision_plataforma` = 7.5); el porcentaje del administrador, de `administraciones`. Los tres se **copian** a la liquidación: si Cacho renegocia su comisión el mes que viene, o si cambia la tasa de IVA, las liquidaciones ya hechas no se mueven, igual que las reservas copian el precio y la política. `porcentaje_iva` queda en `0` si el propietario no discrimina IVA: no hay tasa que mostrar en el comprobante.

## Cuándo se liquida

Cuando el **huésped ingresa**, no cuando se va: es el momento en que el contrato libera la plata que tenía retenida (plan de la entrega del 80 %, paso 0, punto 3). En la práctica: toda reserva `confirmada` o `finalizada` que tenga su fila en `estadias`.

Una **extensión** (decisión **#70**) es una reserva propia y tiene su propia liquidación. No tiene estadía propia, porque el ingreso y el egreso se registran en la reserva original: se liquida **apenas se confirma su pago**, porque el ingreso de la original ya está registrado (**#71**). Viene con `"motivo": "extension"` y `reserva.extiende_reserva_id` dice a qué reserva se le agregaron esas noches.

También se liquidan las **reservas canceladas en las que la política retuvo parte de lo pagado** (decisión **#57**), una vez que la devolución se confirmó en la red y pasaron las **48 hs de la excepción** del propietario, o antes si ya la dio (#64). Si dio una excepción, sale de su parte: `excepcion` es lo que se le devuelve al huésped en la misma transacción, y `importe_propietario` ya la tiene descontada (#65). Se reparten igual que una estadía, sobre lo retenido (seña y saldo confirmados menos la devolución). Vienen con `"motivo": "cancelacion"`, `importe_cobrado` es lo retenido y nunca quedan `retenida_por_deuda`. Si se devolvió todo, no hay liquidación.

Un **no-show** (decisión **#67**) se liquida igual que una cancelación del huésped con todo pagado: se retiene todo lo cobrado y las 48 hs de la excepción corren desde `no_show_en`. Si el propietario ya decidió (dio la excepción o decidió no devolver nada, **#73**), no se espera. Viene con `"motivo": "no_show"`, para que el propietario entienda por qué cobró sin que nadie se alojara.

El importe cobrado es la suma de los pagos **confirmados** de tipo `sena` y `saldo` de esa reserva. Si es menor que el total de la reserva, la liquidación se calcula igual pero queda en **`retenida_por_deuda`** y la respuesta trae `faltante` con lo que falta cobrar: es **RN-16**, *"no se liquida lo que todavía no se cobró"*.

Desde la decisión **#25** de [`../pagos-decisiones.md`](../pagos-decisiones.md) (*no se registra el ingreso sin el saldo pago*), `retenida_por_deuda` casi no debería aparecer: queda como red de seguridad para las estadías registradas antes de esa regla y para cualquier caso en el que lo cobrado no llegue al total.

| Estado | Qué significa |
|---|---|
| `pendiente` | Calculada, lista para transferirle al propietario. El cron la paga en los próximos 10 minutos (si están las billeteras) |
| `retenida_por_deuda` | Falta cobrar parte de la estadía (RN-16). No se puede pagar |
| `pagada` | Ya se le transfirió con `liquidar` del contrato. Tiene `liquidada_en` y `transaccion` |

## La billetera de cobro

`liquidar()` del contrato le manda a cada uno su parte **a su billetera**: `propietarios.billetera` y `administradores.billetera` (decisión **#42**, migración `20261106120000`). Son direcciones públicas, en minúsculas, y se cargan desde el perfil (`POST /datos-fiscales/billetera`).

Los que se registraron antes de esa columna la tienen en `NULL`. **Mientras no la carguen, su liquidación queda `pendiente` y no se paga** (#44): el ETH sigue retenido en el contrato y se liquida cuando la carguen. Nunca se le manda a otra billetera, porque eso mezclaría su plata con la de la plataforma, que es justamente lo que el escrow evita.

Por eso las tres respuestas traen **`faltan_billeteras`**: un arreglo con `"propietario"`, `"administrador"`, los dos, o vacío si se puede liquidar. En una unidad de autogestión no se mira la del administrador, porque no hay comisión que transferirle.

Las billeteras se leen **en el momento de pagar**, no se copian en la liquidación: la plata va a la billetera que la persona tenga cargada cuando se le transfiere, no a la que tenía el día en que se calculó. Es distinto de la condición fiscal y de los porcentajes, que sí se congelan.

## Las liquidaciones del propietario (RF-13)

```
GET /liquidaciones/mias
```

Solo el propietario, y solo las de sus unidades. De la más nueva a la más vieja.

```json
{"liquidaciones": [{
  "id": 3, "estado": "pendiente", "motivo": "estadia", "creado_en": "2026-11-05T18:20:00Z", "liquidada_en": null,
  "transaccion": null,
  "reserva": {"id": 5, "ingreso": "2026-10-27", "egreso": "2026-11-01", "noches": 5, "personas": 2,
              "importe_total": "425000.00", "huesped": "Lucía Sosa",
              "unidad": {"id": 4, "nombre": "Loft del Centro", "localidad": "Villa Gesell", "provincia": "Buenos Aires"}},
  "cobra_iva": true,
  "importe_cobrado": "425000.00", "porcentaje_iva": "21.00", "importe_iva": "73760.33", "base_comisiones": "351239.67",
  "porcentaje_comision_plataforma": "7.50", "comision_plataforma": "26342.98",
  "administrador": {"nombre": "Cacho Fernández", "cuit": "20301234563", "cobra_iva": true, "porcentaje": "10.00",
                    "billetera": "0x90f79bf6eb2c4f870365e785982e1f101e93b906"},
  "comision_administrador": "35123.97",
  "importe_propietario": "363533.05",
  "faltante": null,
  "billetera": "0x70997970c51812dc3a010c7d01b50e0d17dc79c8",
  "faltan_billeteras": []
}]}
```

`administrador` es `null` si la unidad es de autogestión, y entonces `comision_administrador` es `"0.00"`. `faltante` solo trae un importe cuando el estado es `retenida_por_deuda`. `motivo` es `estadia`, `cancelacion` (#57), `no_show` (#67) o `extension` (#70). `reserva.extiende_reserva_id` es `null`, salvo en una extensión. `transaccion` es `null` hasta que se paga; después, `{"tx_hash": "0x…", "red": 84532, "simulado": false}`: con `simulado: false` se puede ver en `https://sepolia.basescan.org/tx/<tx_hash>`. `billetera` es la del propietario logueado (`null` si todavía no la cargó) y `administrador.billetera`, la del administrador.

| Código | Cuándo |
|---|---|
| `200` | Siempre que sea propietario; sin liquidaciones devuelve la lista vacía |
| `401` / `403` | Sin sesión / no es propietario |

## Las comisiones del administrador (RF-09)

```
GET /administrador/comisiones
```

Solo el administrador, y solo las de las unidades que administra. **No** trae los datos fiscales ni el importe final del propietario: factura su comisión aparte y no necesita el resto.

```json
{"comisiones": [{
  "id": 3, "estado": "pendiente", "motivo": "estadia", "creado_en": "2026-11-05T18:20:00Z", "liquidada_en": null,
  "transaccion": null,
  "reserva": {"id": 5, "ingreso": "2026-10-27", "egreso": "2026-11-01", "noches": 5, "...": "..."},
  "propietario": "Elsa Quiroga",
  "base_comisiones": "351239.67", "porcentaje": "10.00", "comision": "35123.97",
  "faltante": null,
  "billetera": "0x90f79bf6eb2c4f870365e785982e1f101e93b906",
  "faltan_billeteras": []
}]}
```

Acá `billetera` es la **del administrador logueado**, la dirección a la que le va a llegar su comisión.

## El comprobante sin valor fiscal (RF-13, RF-19, RN-25)

```
GET /liquidaciones/comprobante?id=3
```

Lo pueden pedir el propietario de la unidad, el administrador de esa liquidación y el backoffice. Según quién lo pida devuelve uno u otro, y lo dice en `para`:

| `para` | Quién lo pide | Qué trae |
|---|---|---|
| `propietario` | El propietario (o el backoffice) | El reparto completo: su condición fiscal y su CUIT o DNI, el importe cobrado, el IVA, la base, las dos comisiones (y el nombre y CUIT del administrador, porque su comisión sale de esta liquidación) y el importe final |
| `administrador` | El administrador | Solo su comisión, con **su** condición fiscal y su CUIT, para facturarla aparte (RF-19). Del propietario, nada más que el nombre |

Los dos traen `"sin_valor_fiscal": true`: el front tiene que mostrarlo al pie. También traen `motivo` y `transaccion`, como los listados. Y los dos traen la billetera de cobro de cada parte (`propietario.billetera`, `administrador.billetera`) y `faltan_billeteras`, porque es parte de cómo se le paga.

Además de los importes, el comprobante trae lo que explica **por qué** se liquidó así:

| Campo | Qué es |
|---|---|
| `reserva.estado` | Cómo terminó la reserva: `finalizada`, `cancelada` o `no_show`. Va también en los listados |
| `cancelacion` | `{"por": "huesped"\|"propietario"\|"plataforma", "motivo": "…"\|null, "cuando": "…Z"}`, o `null` si no se canceló |
| `politica` | La política de cancelación que decidió lo que se retuvo, o `null` si esta liquidación no pasó por ninguna (una estadía, una extensión o un cambio de fechas). Ver abajo |
| `excepcion_en` | Cuándo el propietario decidió la excepción (#65), o `null`. El importe ya venía en `excepcion` |
| `transaccion.enlace` | La URL de la transacción en BaseScan, o `null` si todavía no salió o si fue simulada (la red local no tiene explorador). Lo arma el back, que es el que sabe en qué red salió |
| `faltan_datos_para_facturar` | **Solo en el del administrador**: cuáles de `["cuit", "dni"]` no tiene cargados. Sin CUIT no puede facturar su comisión aparte (RF-19), así que el comprobante se lo avisa |

`politica` tiene esta forma:

```json
{
  "caso": "cancelacion_huesped",
  "tramo": "de_15_a_30",
  "dias_hasta_cobro": 20,
  "porcentaje_retencion": "50.00",
  "retenciones": {"mas_de_30": "30.00", "de_15_a_30": "50.00", "menos_de_15": "70.00"}
}
```

`caso` dice cuál de las tres situaciones fue, porque cada una se explica distinto:

| `caso` | Cuándo | `tramo` y `porcentaje_retencion` |
|---|---|---|
| `cancelacion_huesped` | Canceló el huésped: se retuvo el tramo que le tocaba | Con valor |
| `cancelacion_sin_politica` | Canceló el propietario o la plataforma: se le devolvió todo (#63) | `null`: no hubo tramo que aplicar |
| `no_show` | El huésped no se presentó: se retuvo todo lo pagado (#67) | `null` |

El tramo se mide **el día en que canceló** contra `fecha_cobro`, con los mismos cortes que la devolución (`Devolucion::tramo`): si se midiera contra hoy, el comprobante de una cancelación vieja diría un tramo y la plata devuelta otro. `retenciones` son los tres porcentajes que el huésped aceptó al reservar, y van siempre: son los que justifican la retención en un comprobante que se imprime.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"comprobante": {...}}` | |
| `404` | `{"error": "No encontramos ese comprobante"}` | No existe, no es suya o el id no es válido. La liquidación de otro "no existe", así nadie averigua importes ajenos probando números |
| `401` / `403` | | Sin sesión / es huésped u operador |

## Generar y pagar (la plataforma)

Liquidar es tarea de la plataforma, así que estas dos rutas son **solo del backoffice**: el propietario no genera sus propias liquidaciones.

```
POST /liquidaciones/generar
```

Calcula y guarda las liquidaciones de las estadías (y de las canceladas con retención, #57) que todavía no se liquidaron. Es **idempotente**: una estadía se liquida una sola vez, lo garantiza el índice único de `reserva_id`, así que pedirla dos veces no duplica nada. Responde `{"ok": "Se liquidaron 3 estadías", "generadas": 3}`.

Lo mismo se puede correr por consola, para dejarlo en un cron:

```bash
php scripts/generar-liquidaciones.php             # muestra qué liquidaría, sin guardar nada
php scripts/generar-liquidaciones.php --guardar   # las calcula y las guarda
```

### Pagar

**Normalmente no hace falta pedirlo**: el cron de las tareas frecuentes corre `php scripts/pagar-liquidaciones.php` cada 10 minutos y paga todas las pendientes, confirma las que quedaron en camino y vuelve a mandar las que fallaron (#60). El backoffice puede pagar una en el momento:

```
POST /liquidaciones/pagar
{"liquidacion_id": 3}
```

La plataforma manda **una** transacción `liquidar(reservaId, destinatarios[], montos[])` al contrato (`PagoDeLiquidacion`): el propietario recibe su importe, el administrador su comisión y la plataforma la suya, en su billetera (#58). Se reparte en wei lo que le queda a la reserva en el contrato, en la proporción de los pesos (#59). Queda un pago de tipo `liquidacion` por billetera, con el mismo `tx_hash`, y la liquidación pasa a `pagada` cuando la transacción se confirma.

| Código | Cuerpo | Cuándo |
|---|---|---|
| `200` | `{"ok": "Liquidación pagada", "tx_hash": "0x…"}` | Se confirmó en un bloque |
| `202` | `{"ok": "La liquidación salió: se confirma en unos minutos", "tx_hash": "0x…"}` | Salió pero no entró en un bloque a tiempo: la confirma el cron |
| `503` | `{"error": "No se pudo mandar la liquidación a la red: …"}` | La red falló: los pagos quedan pendientes y el cron la vuelve a mandar |
| `409` | `{"error": "Esa liquidación ya estaba pagada"}` | |
| `409` | `{"error": "Esa liquidación ya se está pagando: se confirma en unos minutos"}` | Ya salió (o la está mandando el cron) |
| `409` | `{"error": "A esta reserva no le queda nada en el contrato de la red 84532: …"}` | Se pagó en otra red (por ejemplo, la simulada) |
| `409` | `{"error": "Esa liquidación está retenida: todavía no se cobró toda la estadía"}` | RN-16 |
| `409` | `{"error": "El propietario todavía no cargó su billetera de cobro: ..."}` | Falta una billetera (#44). También el caso del administrador y el de los dos |
| `202` | `{"ok": "La liquidación quedó anotada: sale en unos minutos", "tx_hash": null}` | Otro proceso estaba mandando esa reserva justo en ese momento: no se manda dos veces, sale con el reintento del cron |
| `404` | `{"error": "No encontramos esa liquidación"}` | |

**Aviso por mail:** cuando la liquidación queda `pagada` (al confirmarse la transacción, la pague el backoffice o el cron), le llega un mail al propietario con lo que recibió y otro al administrador de la unidad, si tiene, con su comisión (`LiquidacionMail`). Los dos dicen el motivo: estadía, cancelación del huésped, cancelación por saldo impago, no-show, extensión o cambio de fechas. En una cancelación o un no-show cuentan también cuánto pagó el huésped, cuánto se le devolvió y cuánto se retuvo. Si el mail falla, la liquidación igual queda pagada y el error va al log. Se manda una sola vez: solo cuando la liquidación pasa de `pendiente` a `pagada`.

### Listado del backoffice

```
GET /backoffice/liquidaciones
```

Todas las liquidaciones, de la más nueva a la más vieja, para la pantalla del backoffice que genera y paga a mano sin esperar al cron. Trae también `sin_liquidar`: cuántas reservas están listas para liquidarse y todavía no se liquidaron (las que crea `POST /liquidaciones/generar`).

```json
{
  "sin_liquidar": 2,
  "liquidaciones": [
    {
      "id": 3, "estado": "pendiente", "situacion": "para_pagar", "motivo": "estadia",
      "creado_en": "2026-11-20T13:00:00Z", "liquidada_en": null, "transaccion": null,
      "reserva": {"id": 12, "ingreso": "2026-11-08", "egreso": "2026-11-13", "noches": 5, "huesped": "Juan Pérez", "unidad": {"nombre": "Casa del Bosque", "...": "..."}},
      "propietario": "Marisa Gómez", "administrador": "Cacho Fernández",
      "pagado_huesped": "425000.00", "devuelto_huesped": "0.00",
      "importe_cobrado": "425000.00", "importe_propietario": "329375.00",
      "comision_administrador": "63750.00", "comision_plataforma": "31875.00", "excepcion": "0.00",
      "faltante": null, "faltan_billeteras": []
    }
  ]
}
```

`pagado_huesped` es lo que pagó el huésped (seña y saldo confirmados) y `devuelto_huesped`, lo que se le devolvió por la política de cancelación (las devoluciones que no fallaron). Con eso la cuenta cierra: `pagado_huesped` = `devuelto_huesped` + `importe_cobrado`, e `importe_cobrado` = `importe_propietario` + `comision_administrador` + `comision_plataforma` + `excepcion`. En una estadía normal `devuelto_huesped` es `"0.00"`.

`situacion` dice qué se puede hacer con cada una:

| `situacion` | Qué significa |
|---|---|
| `para_pagar` | Pendiente, con las billeteras cargadas y sin pagos anotados: se puede pagar |
| `saliendo` | Ya tiene pagos anotados: salió (o la está mandando el cron) y falta que se confirme |
| `sin_billetera` | Falta la billetera del propietario o del administrador (`faltan_billeteras`, #44) |
| `retenida` | Retenida por deuda (RN-16) |
| `pagada` | Pagada |

`401` sin sesión, `403` si no es del backoffice.

### Que no se pague dos veces

El backoffice y el cron pueden querer pagar la misma liquidación a la vez. Hay cuatro protecciones, de la base al contrato:

1. **Al generar**: el índice único de `reserva_id` en `liquidaciones`. Si los dos generan a la vez, el segundo choca con la clave duplicada y lo saltea.
2. **Al anotar los pagos**: `PagoDeLiquidacion::pagar` traba la fila de la liquidación (`SELECT … FOR UPDATE`) y, con la fila trabada, se fija si ya hay pagos de esa reserva con una lectura con bloqueo, que ve lo último confirmado. El segundo pedido espera al primero, ve sus pagos y responde `409`.
3. **Al mandar la transacción**: un candado de MySQL por reserva (`GET_LOCK('liquidar_reserva_<id>')`). Mientras uno la manda, el otro no hace nada. El `tx_hash` se anota **apenas sale la transacción**, antes de esperar la confirmación: si el proceso se corta mientras espera, el cron solo pregunta cómo terminó y no la vuelve a mandar. Además, el cron solo reintenta lo que tiene más de 5 minutos, y dos copias del cron no corren a la vez (`GET_LOCK('pagar_liquidaciones')`).
4. **En el contrato**: `liquidar()` nunca deja sacar de una reserva más de lo que entró (`FondosInsuficientes`). Aunque todo lo anterior fallara, una segunda transacción revertiría sin mover ETH.

Lo prueba `LiquidacionesTest::testSiOtroProcesoLaEstaMandandoNoSeMandaDosVeces`: con la reserva trabada por otro proceso, el pedido del backoffice la deja anotada (`202`), un segundo pedido da `409`, y el cron la manda una sola vez.


## Tablas

- **`liquidaciones`**: `20261105160000_crear_tabla_liquidaciones.php`, con la forma del DER v2. Una fila por reserva (índice único), con la copia de la condición fiscal y de los dos porcentajes, y los cuatro `CHECK` que no dejan guardar una liquidación que no cierre.
- Usa `reservas`, `estadias`, `pagos`, `unidades`, `administraciones`, `propietarios`, `administradores` y `parametros`, sin modificar ninguna.
