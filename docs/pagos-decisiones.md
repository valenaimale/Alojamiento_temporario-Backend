# Decisiones del Rol 2: pagos y reservas

Las decisiones que tomamos al implementar la parte del Rol 2 del plan de la entrega del 80 %, y por qué. Las que dicen **a charlar** conviene confirmarlas con el equipo; las que dicen **decidido (06/11)** ya las definió el equipo y falta implementarlas donde se indica. El contrato de la API está en [`api/pagos.md`](api/pagos.md) y [`api/reservas.md`](api/reservas.md).

## Verificación de los pagos

| # | Decisión | Por qué |
|---|---|---|
| 1 | El controlador no habla con la red: usa una interfaz, `VerificadorPagos`. Hoy hay un solo verificador, `VerificadorSimulado`, que se elige con `pagos.verificador` (variable `PAGOS_VERIFICADOR`). `Blockchain.php` va a ser otro verificador con la misma interfaz. | Así avanzamos sin el contrato del Rol 1. Cuando esté, cambia una variable y no cambia ni el controlador ni la base. |
| 2 | El simulado decide por cómo termina el hash: **`dead`** falla, **`0000`** queda pendiente y **cualquier otro** se confirma. | Se prueban los tres casos sin MetaMask, en los tests y desde el front. |
| 3 | El simulado guarda los pagos con `red` = **31337** (Anvil) y la billetera `0x…beef`. | Para que un pago de mentira nunca se confunda con uno real de Base Sepolia (84532). |
| 4 | Una transacción todavía pendiente (202) **no guarda nada**: el front vuelve a preguntar con el mismo hash. | Evita filas a medias. El estado `pendiente` de `pagos` queda sin usar por ahora. |
| 5 | Un intento fallido se guarda como `fallido` **solo si se sabe qué billetera lo mandó**. | `pagos.billetera` es obligatoria en la tabla de Valentino. |
| 6 | **El motivo del fallo no se guarda.** Va en la respuesta (402) y en el mail. | La tabla `pagos` es la de Valentino, definitiva, y no tiene esa columna. Si se quiere guardar, habría que pedirle una migración. |
| 7 | Un mismo `tx_hash` no paga dos cosas, **cualquiera sea la billetera**. Se compara en minúsculas. | La base lo asegura solo por billetera (`uq_pagos_tx_billetera`); el controlador lo hace más estricto. |
| 8 | La reserva se traba con `FOR UPDATE` mientras se confirma el pago. | Dos confirmaciones al mismo tiempo no generan dos pagos. Con el verificador real hay que ponerle un timeout corto al RPC, porque la reserva queda trabada mientras tanto. |
| 9 | La reserva de otro huésped responde **404**, no 403. | Nadie averigua qué reservas existen probando números. |

## Montos

| # | Decisión | Por qué |
|---|---|---|
| 10 | Pesos a wei: `pesos × 10^18 ÷ pesos_por_eth`, con **bcmath**, **truncando** los decimales de wei. | Los floats pierden precisión con números de 18 cifras. Por eso agregamos `bcmath` al `Dockerfile`. |
| 11 | `monto_wei` viaja en el JSON como **texto**. | No entra en un `Number` de JavaScript sin perder precisión: el front lo pasa a `BigInt`. |
| 12 | El tipo de cambio se toma del parámetro `pesos_por_eth` en el momento de pagar, y se guarda una foto en cada pago. | Lo pide la tabla de Valentino. Si cambia el parámetro, los pagos viejos conservan el suyo. |

## Seña y vencimiento de la reserva pendiente

| # | Decisión | Por qué |
|---|---|---|
| 13 | El plazo para pagar la seña es `minutos_bloqueo_reserva` (tabla `parametros`, **15** por defecto; **10** desde el 14/11, #74), y se guarda en `reservas.bloqueo_expira_en` en UTC. | Configurable sin tocar código. UTC para no depender de la zona horaria del servidor. |
| 14 | ~~**Vencimiento sin cron.**~~ **Reemplazada por la #74** (ahora `marcar-expiradas.php` lo anota en la base). Antes: **Vencimiento sin cron:** una pendiente vencida deja de ocupar noches al instante (todas las consultas lo miran), se muestra como `expirada`, y en la base se anota `expirada` recién cuando alguien la toca (pagar o cancelar). | No hace falta un cron en Railway y nunca hay una ventana en la que una reserva vencida bloquee fechas. |
| 15 | ~~Las pendientes creadas antes de la migración no vencen.~~ **Reemplazada por la #74:** la migración del 14/11 las pasó a `expirada`. Antes: las pendientes creadas antes de la migración (`bloqueo_expira_en` en NULL) **no vencen**. | No liberamos de golpe fechas de reservas que ya existían. |
| 16 | Para que la vencida no ocupe, tocamos también `BloqueosController`, `AgendaOperadorController` y `HuespedesReservaController`, con cambios de una o dos líneas. | Si no, el propietario no podía bloquear esas fechas y el operador las veía en la agenda. Son archivos de otros roles: **avisar a sus dueños**. |
| 17 | ~~Una unidad con **0 % de seña** crea la reserva directamente `confirmada`.~~ **Reemplazada por la #52:** la seña es de al menos el 1 % y toda reserva nace pendiente. | Con 0 % el contrato no aceptaba el saldo. |
| 18 | Cancelar una pendiente es un `UPDATE` condicional: solo cambia si sigue pendiente y sin vencer. | Si se paga y se cancela al mismo tiempo, gana uno solo (409 "La reserva cambió mientras la cancelabas"). |

## Saldo

| # | Decisión | Por qué |
|---|---|---|
| 19 | Al reservar se guardan `monto_faltante` (total − seña) y `fecha_cobro`: `dias_cobro_saldo` días antes del ingreso (5 por defecto), o hoy si se reserva con menos anticipación. La migración completa estas dos columnas en las reservas que ya existían. | Lo pide el plan. Los usan el saldo, los recordatorios (Rol 4) y los tramos de la política. |
| 20 | Pagar el saldo deja `monto_faltante` en **0**; no agregamos una columna "saldo pagado". | El dato ya está: lo que falta es 0, y el pago queda en `pagos` con `tipo = 'saldo'`. |
| 21 | `POST /pagos/confirmar` acepta un `tipo` **opcional**. Si no viene: una pendiente paga la seña y una confirmada el saldo. | Respeta la firma del plan (`{reserva_id, tx_hash}`) y deja al front ser explícito. |
| 22 | El saldo se puede pagar **antes** de la `fecha_cobro`. | No hay motivo para impedirlo; el ETH queda en el contrato igual. |
| 23 | **El plazo cambió con la #75 (20/11): ahora es la misma `fecha_cobro`, sin gracia; la cancelación automática sigue igual.** **Decidido (06/11):** pasada la `fecha_cobro`, el huésped tiene **3 días** para pagar el saldo, o hasta el **día del ingreso** si eso llega antes (pasa cuando se reserva con menos de 3 días de anticipación); ese día lo puede pagar al llegar. Mientras tanto figura `vencido` y se puede pagar. Si vence ese plazo sin pagar, **la reserva se cancela sola** como una cancelación del huésped con el tramo de **menos de 15 días** (#30): se retiene ese % de la seña y se le devuelve el resto. **Hay que avisarlo al reservar**: en la pantalla de la reserva, en el mail de la seña confirmada y en los recordatorios del saldo. **Hecho (07/11):** `scripts/cancelar-saldos-vencidos.php` (cron diario) las cancela con `CancelacionConDevolucion`, la misma lógica que usa el huésped, y con el plazo de `CobroDelSaldo::limiteDePago` (el mismo que anuncian los mails). El mail de la seña confirmada avisa el plazo y la retención, y `GET /pagos/saldo` devuelve `limite_pago`. | Con cripto no hay "cobro automático con reintentos" (L2-8): el huésped tiene que firmar, así que sin una consecuencia el saldo podría no pagarse nunca. Una deuda (L2-9) no se puede cobrar con cripto. El plazo no pasa del ingreso porque el saldo es obligatorio para entrar (#25). |
| 24 | El saldo no se paga antes de la seña, ni en una reserva cancelada, vencida o finalizada. | |
| 25 | **Decidido (06/11):** **no se registra el ingreso sin el saldo pago** (`monto_faltante` = 0). Si falta, el back responde 409 y el huésped lo paga en el momento desde MetaMask. **Falta implementarlo** en `EstadiasController`. | El ingreso dispara la liquidación (`liquidar` del contrato): sin el saldo, en el contrato está solo la seña y el propietario cobraría de menos. |
| 26 | En las reservas viejas sin `monto_faltante`, `puede_pagar_saldo` es `false`. | No inventamos un saldo que no está guardado. |

## Avisos

| # | Decisión | Por qué |
|---|---|---|
| 27 | Mails de seña confirmada, seña fallida, saldo confirmado y saldo fallido (`mail/AvisoPagoMail.php`). **Si el mail falla, no falla el pago:** queda en el log. | El pago ya quedó registrado; la respuesta no puede fallar por el mail. |
| 28 | Los horarios en los mensajes van en hora de Argentina; en el JSON, en UTC (`…Z`). | El huésped lee el mensaje tal cual; el front convierte el UTC a su zona. |

Aviso al propietario (20/11, plan del 28/11): al confirmarse la seña, `mail/ReservaNuevaMail.php` le avisa la reserva nueva al **propietario** y, si la unidad tiene, a su **administrador**: unidad, fechas, personas, total y seña cobrada (o "ya pagado entero" si fue pago total, #75). En una **reserva grupal** sale **un mail por persona** con sus unidades del grupo (las unidades pueden ser de dueños distintos; el administrador recibe uno con todas). Como los demás avisos, si el mail falla queda en el log y el pago no falla.

## Cancelar con devolución

| # | Decisión | Por qué |
|---|---|---|
| 29 | Se cancela una reserva **pendiente** (sin vencer) o **confirmada**, solo **antes del día del ingreso**. Una estadía empezada o finalizada no se cancela desde la app. | Una vez que el huésped entró, el caso deja de ser una cancelación: es otra cosa, como irse antes o un problema en la unidad. |
| 30 | La retención es el % **de la seña** del tramo, según los días que faltan hasta la `fecha_cobro`: más de 30, de 15 a 30 (con los dos bordes incluidos) o menos de 15. Si la fecha de cobro ya pasó, cuenta como menos de 15. | Es la política tal como quedó con la corrección del profesor. |
| 31 | ~~**Decidido:** si el saldo ya está pago, **se devuelve entero**.~~ **Reemplazada por la #62.** El tramo se sigue calculando por la fecha: el que pagó antes de tiempo no queda penalizado. | El huésped nunca pierde más que la seña. Si pagó en término, ya está a menos de 15 días del cobro. |
| 32 | Las cuentas se hacen sobre **los pagos confirmados, en wei**, y no sobre los montos de la reserva. La retención en pesos se redondea a centavos; en wei se trunca. | Así nunca se pide devolver más ETH del que entró al contrato para esa reserva, aunque cambie `pesos_por_eth`. |
| 33 | Se devuelve a la **billetera que pagó la seña**, aunque el saldo lo haya pagado otra. | El contrato solo deja devolverle a quien pagó la reserva, y tiene que ser una sola dirección. |
| 34 | **Decidido:** el firmador es intercambiable (`FirmadorPagos`, con `pagos.firmador` o `PAGOS_FIRMADOR`). Hoy está `FirmadorSimulado`: red 31337, da la transacción por confirmada con un hash al azar, y a una billetera que termina en `dead` no le puede mandar nada, para probar los fallos. | Igual que el verificador: la cancelación queda completa y probada sin el contrato. El firmador real, con `PLATAFORMA_CLAVE_PRIVADA` y una librería de Composer, se agrega sin tocar el controlador. |
| 35 | El orden es: se cancela la reserva y se anota la devolución `pendiente` (en una transacción de la base), después se manda la transacción a la red, y recién ahí se anota el `tx_hash`. | La red nunca deja una reserva a medio cancelar. Si falla, la reserva queda cancelada y la devolución pendiente. |
| 36 | Las devoluciones que fallaron las reintenta `scripts/reintentar-devoluciones.php`, a mano o con un cron. Toma solo las de más de 5 minutos y usa un candado de MySQL para no correr dos veces al mismo tiempo. | Para no mandar dos veces la misma devolución. Igual, el contrato no deja devolver más de lo que entró. |
| 37 | La devolución se guarda en `pagos` con `tipo = 'devolucion'`. La retención no se guarda aparte: es lo pagado menos lo devuelto. | No hace falta tocar la tabla de Valentino. Las liquidaciones (Rol 4) la pueden calcular. |
| 38 | Se le avisa por mail al propietario **antes** de mandar la devolución (L2-18), y al huésped después, con lo retenido y lo devuelto. | Lo pide L2-18. |
| 39 | **Resuelta por las #64 y #65:** la devolución sigue saliendo en el momento y la excepción sale aparte, con `liquidar`. **Decidido (06/11):** para esta entrega la devolución sale **en el momento**. **Para la entrega final es obligatoria** la excepción manual del propietario (L2-19: cambiar el monto **antes** de que la devolución se efectivice). Para hacerla hay que demorar la devolución (por ejemplo, unas horas) para que el propietario pueda intervenir, porque el contrato deja devolver **una sola vez** por reserva. | Hoy lo prioritario es el circuito del dinero. Demorar la devolución también cambia lo que ve el huésped. |
| 40 | `GET /reservas/cancelacion` muestra lo mismo que se va a devolver, sin cambiar nada (L2-3). | El huésped ve el monto antes de confirmar. |
| 41 | La reserva se traba con `FOR UPDATE` al cancelar. | Una cancelación y un pago del saldo al mismo tiempo no se pisan: una de las dos ve la reserva ya cambiada (409). |

## Billeteras

| # | Decisión | Por qué |
|---|---|---|
| 42 | **Decidido (06/11):** propietarios y administradores tienen una **billetera de cobro** (columna `billetera`, migración `20261106120000`), **obligatoria** en el registro y en "hacerme propietario". Es la dirección pública (`0x` + 40 hexadecimales), se guarda en minúsculas y se carga o cambia desde el perfil (`POST /datos-fiscales/billetera`). | `liquidar` del contrato necesita a qué billetera mandarle su parte al propietario y su comisión al administrador. |
| 43 | El CBU, el alias y el titular **se sacan** (03/12/2026; antes se mantenían). | Nunca se usaron: todo se cobra en ETH en la billetera. Pedirlos solo complicaba el registro. |
| 44 | Los que se registraron antes tienen la billetera en `NULL` hasta que la carguen. **Mientras no la carguen, sus liquidaciones quedan pendientes**: el ETH sigue retenido en el contrato, y `liquidar` se puede hacer después. | No se les puede inventar una billetera. Mandar su parte a la plataforma mezclaría su dinero con el de la plataforma, que es lo que el escrow evita. |
| 45 | **El huésped no tiene columna de billetera.** Su billetera es la que pagó la seña (`pagos.billetera` y, en el contrato, `reservas(id).huesped`). | El contrato solo deja devolverle a esa billetera (#33), también cuando cancela el propietario. |

## Relación con Jira (proyecto L2)

Estado al 06/11/2026. Cada historia tiene un comentario con el detalle de lo hecho y lo que falta. Ninguna está en "Listo": a todas les falta el front (Rol 3), y a las de pagos, la red real (Rol 1).

| Historia | Estado | Qué se hizo en el back | PR |
|---|---|---|---|
| L2-28 Reservar y pagar la seña | En curso | Reserva pendiente con plazo, pago de la seña, vencimiento. **Diferencias:** no se tokeniza tarjeta (es ETH), y si el pago falla la reserva no se cancela: se puede reintentar hasta que vence. | #23 |
| L2-30 Notificación de pago rechazado | En curso | 402 con el motivo y mail, para la seña y el saldo. | #23, #24 |
| L2-8 Cobro automático del saldo | En curso | Pago del saldo. **Diferencia:** con cripto no puede ser automático, porque firma el huésped. Los recordatorios son del Rol 4 (RF-25). | #24 |
| L2-18 Cancelar como huésped | En curso | Vista previa de la devolución, cancelación con retención por tramo, aviso al propietario. L2-3 parece un duplicado. | #24 |
| L2-9 Deuda por saldo no cobrado | Por hacer | Se reemplaza por la cancelación automática de la decisión #23: con cripto una deuda no se puede cobrar. | — |
| L2-19 Excepción manual a la retención | Hecho (12/11) | Decisiones #64 a #66. | — |
| Épicas L2-6 y L2-12 | En curso | Contienen L2-8 y L2-18. | — |

## Pendiente del Rol 2

- ~~Para la entrega final: la excepción del propietario (#39, L2-19).~~ Hecho (#62 a #66).
- ~~Rol 4: llamar a `liquidar(...)` desde `LiquidacionesController`.~~ Hecho (#58 a #61).

## Red real (07/11)

| # | Decisión | Por qué |
|---|---|---|
| 46 | `VerificadorBlockchain` (`PAGOS_VERIFICADOR=blockchain`) lee el recibo con `eth_getTransactionReceipt` y busca el log `PagoRealizado` **emitido por `CONTRATO_DIRECCION`**, de esa reserva (`topics[1]`) y de ese tipo. Sin recibo es `pendiente` (202), aunque el nodo todavía no conozca la transacción: MetaMask la manda por su propio RPC. | Lo pide el README del contrato: cualquiera puede desplegar otro contrato con un evento igual. |
| 47 | Se acepta un pago **igual o mayor** al pedido, y se guarda en `pagos.monto_wei` **lo que entró de verdad** (el monto del evento). Uno menor falla (402). | El contrato acepta una sola seña por reserva: rechazar un pago de más dejaría el ETH trabado. Las devoluciones se calculan sobre lo que entró (#32). |
| 48 | `FirmadorBlockchain` (`PAGOS_FIRMADOR=blockchain`) firma con `PLATAFORMA_CLAVE_PRIVADA` una transacción EIP-155 (`FirmaEthereum`, con `simplito/elliptic-php` y `kornrunner/keccak`; necesita la extensión **gmp**, agregada al `Dockerfile` y al CI). Antes controla que el RPC sea de la red 84532 y estima el gas: si el contrato la rechazaría, no se manda y la devolución queda pendiente. | La firma es la del ejemplo oficial de EIP-155 (test unitario). Estimar el gas evita pagar gas por una transacción que va a revertir. |
| 49 | Un candado de MySQL (`firmador_plataforma`) rodea el nonce y el envío. | Dos cancelaciones al mismo tiempo no mandan dos transacciones con el mismo nonce. |
| 50 | El firmador espera hasta ~10 s a que la transacción entre en un bloque; si no, queda `pendiente` con su `tx_hash` y la confirma `reintentar-devoluciones.php`. Si revirtió o la red no la conoce, le borra el `tx_hash` y la vuelve a mandar. | Base hace un bloque cada 2 s: casi siempre se confirma en el momento y el huésped ve "Te devolvimos". |
| 51 | La cancelación con devolución está en `CancelacionConDevolucion`, que usan el huésped (`POST /reservas/cancelar`) y el script del saldo vencido. | Las dos tienen que hacer exactamente lo mismo con la plata. |

### Variables de Railway para la red real

`PAGOS_VERIFICADOR=blockchain`, `PAGOS_FIRMADOR=blockchain`, `BLOCKCHAIN_RPC_URL`, `CONTRATO_DIRECCION` y `PLATAFORMA_CLAVE_PRIVADA` (`BLOCKCHAIN_RED` es opcional: 84532 por defecto). Con `simulado` (el valor por defecto) todo sigue funcionando sin red.

### Tareas programadas

Las corre `scripts/tareas-programadas.php` desde dos servicios con cron de Railway (#54; los pasos están en `despliegue.md`, "Pagos reales"):

| Grupo | Cada cuánto | Scripts, en orden |
|---|---|---|
| `frecuentes` | Cada 10 minutos | `marcar-expiradas.php` (anota `expirada` en las pendientes que no pagaron la seña, #74), `reintentar-devoluciones.php` (confirma las devoluciones en camino y reintenta las que no salieron, #36 y #50), `generar-liquidaciones.php --guardar` (Rol 4; también las canceladas, #57) y `pagar-liquidaciones.php` (manda `liquidar`, #60) |
| `diarias` | Una vez por día, 09:00 UTC (6 de Argentina) | `cancelar-saldos-vencidos.php` (#23) y después `enviar-recordatorios.php --enviar` (Rol 4), así una reserva recién cancelada no recibe recordatorio |

## Activar los pagos reales (10/11)

| # | Decisión | Por qué |
|---|---|---|
| 52 | **Decidido (10/11, Rol 1):** la seña de una unidad es de **al menos el 1 %** (`PoliticaController` y el CHECK de la migración `20261110120000`, que sube al 1 % las unidades que tenían menos). Toda reserva nace **pendiente** y se confirma al pagar la seña; reemplaza a la #17. | El contrato rechaza `pagarSaldo` si antes no se pagó la seña (`SinSena`): una reserva sin seña no se podría pagar nunca con ETH. Exigir un mínimo es un cambio chico en el back; cambiar el contrato obliga a desplegar otro. |
| 53 | **Decidido (10/11):** antes de activar los pagos reales se **borran las reservas simuladas** de producción con `scripts/borrar-reservas-simuladas.php` (sin `--borrar` solo las lista). Son las que tienen algún pago de otra red (31337) y las confirmadas sin una seña confirmada en la red real. | En el contrato no hay nada de ellas: con el firmador real, su devolución o su liquidación fallarían siempre y quedarían pendientes para siempre. Eran datos de prueba. |
| 54 | Las tareas que tienen que pasar solas corren con `scripts/tareas-programadas.php frecuentes\|diarias`, en **dos servicios con cron de Railway** que usan la misma imagen que el back. Cada script corre en su propio proceso: si uno falla, los otros corren igual. | Un cron de Railway es un servicio cuyo comando arranca, hace su trabajo y termina. Con dos grupos alcanza para las cuatro tareas, y todas son seguras de repetir (candados e índices únicos). |
| 55 | `scripts/verificar-blockchain.php` controla, sin gastar gas, que el RPC sea de la red configurada, que haya un contrato en `CONTRATO_DIRECCION`, que su dueña (`owner()`) sea la billetera de `PLATAFORMA_CLAVE_PRIVADA` y que esa billetera tenga ETH para el gas. **Nunca muestra la clave**, solo la dirección pública que sale de ella. | Si la clave no es la de la dueña, `devolver` y `liquidar` fallan siempre con `OwnableUnauthorizedAccount`. Conviene saberlo antes de activar, no con la primera cancelación. |
| 56 | La respuesta de `POST /reservas/cancelar` incluye `devolucion.red` y `devolucion.simulado`. | Con la red 84532 y `simulado: false`, el front enlaza la devolución en BaseScan; con la simulada, no. |

## Liquidar con el contrato (11/11)

En la prueba de punta a punta del 11/11 la seña retenida de una cancelación quedó en el contrato sin camino para salir, y el saldo de una estadía tampoco le llegaba a nadie: el back calculaba las liquidaciones pero nunca llamaba a `liquidar`.

| # | Decisión | Por qué |
|---|---|---|
| 57 | **Decidido (11/11, Rol 1):** también se liquidan las **reservas canceladas en las que la política retuvo parte de la seña** (también las del saldo vencido, #23), **igual que una estadía**: IVA si el propietario lo discrimina, comisión de la plataforma y del administrador, sobre lo retenido (seña y saldo confirmados menos la devolución confirmada). Se liquidan recién cuando la devolución se confirmó en la red. Nunca quedan `retenida_por_deuda`, y la respuesta las marca con `"motivo": "cancelacion"`. | La seña retenida compensa al propietario por las noches que no pudo vender. Hasta que la devolución se confirma no se sabe cuánto queda en el contrato. |
| 58 | **Decidido (11/11, Rol 1):** la comisión de la plataforma se manda, con el mismo `liquidar`, a **la billetera de la plataforma** (la dueña del contrato, la que sale de `PLATAFORMA_CLAVE_PRIVADA`). | Así a la reserva no le queda nada en el contrato, y no hace falta otra variable. Lo que queda en el contrato solo se puede sacar con `devolver` o `liquidar`. |
| 59 | Se reparte en wei **lo que le queda a la reserva en el contrato** (lo que entró menos lo que salió), en la proporción de los pesos de la liquidación. Cada parte se redondea para abajo y los restos (unos pocos wei) van a la plataforma, o al propietario si la plataforma no cobra comisión (`Liquidacion::repartirWei`). | Nunca se le pide al contrato más de lo que hay (`FondosInsuficientes`), y no quedan restos trabados. |
| 60 | Una liquidación se paga con **una sola transacción** `liquidar` con todas las partes, y se anota un pago `liquidacion` por billetera, con el mismo `tx_hash` (si dos partes van a la misma billetera, se suman). La paga solo el cron de las tareas frecuentes (`scripts/pagar-liquidaciones.php`), o el backoffice con `POST /liquidaciones/pagar`; los dos usan `PagoDeLiquidacion`. Queda `pagada` cuando la transacción se confirma en un bloque. | Mismo orden que las devoluciones (#35): primero se anota y después se manda; si la red falla, el script la vuelve a mandar. Si se cayera a la mitad, el contrato no deja sacar más de lo que entró. |
| 61 | Las respuestas de liquidaciones y comisiones traen `motivo` (`estadia` o `cancelacion`) y `transaccion` (`tx_hash`, `red` y `simulado`, o `null` si todavía no salió). | El propietario y el administrador ven en BaseScan la transferencia que recibieron. |

## Cancelación del propietario y excepción (12/11)

| # | Decisión | Por qué |
|---|---|---|
| 62 | **Decidido (12/11, Rol 1):** si el huésped cancela **después de pagar el saldo, no se le devuelve nada**: se retiene todo lo que pagó. Solo recupera algo si el propietario le da una excepción (#64). Reemplaza a la #31. Con solo la seña pagada, sigue la retención por tramo (#30). | El propietario no está obligado a devolver nada cuando la estadía ya está paga. |
| 63 | **Decidido (12/11):** el **propietario puede cancelar** una reserva de su unidad (pendiente sin vencer, o confirmada antes del día del ingreso) con un **motivo obligatorio** (`POST /unidades/reservas/cancelar`). Se le devuelve al huésped **todo lo que pagó**, seña y saldo (`Devolucion::total`), por la misma `CancelacionConDevolucion` que usa el huésped, y se le avisa por mail con el motivo. Como no se retiene nada, no hay liquidación. | El huésped no tiene la culpa: no puede perder nada. |
| 64 | **Decidido (12/11):** cuando cancela el huésped (o la plataforma por el saldo vencido) y se retiene algo, el propietario tiene **48 hs** para darle una **excepción**: devolverle parte o todo lo que le toca a él de lo retenido (`POST /unidades/reservas/excepcion`). Una sola vez por reserva. Mientras corren las 48 hs la cancelada **no se liquida**, así lo retenido sigue en el contrato; dada la excepción, se liquida enseguida. La devolución por la política sigue saliendo **en el momento** (#39). Se guarda en `reservas.cancelada_en`, `cancelada_por`, `excepcion` y `excepcion_en` (migración `20261112120000`). | El huésped recibe su devolución sin esperar, y el propietario tiene tiempo para decidir. |
| 65 | **Decidido (12/11, Rol 1):** el máximo de la excepción es **lo que le tocaría al propietario** en la liquidación de lo retenido (`Liquidacion::retenidoYMaximo`): el **administrador y la plataforma cobran siempre su comisión**. La excepción sale de la parte del propietario (`liquidaciones.excepcion`, y el CHECK del reparto la descuenta) y le llega al huésped **en la misma transacción `liquidar`**, como un pago de tipo `excepcion` a la billetera que pagó la seña. | El contrato deja `devolver` una sola vez por reserva, pero `liquidar` se puede llamar varias veces y a cualquier billetera. Así no hace falta demorar la devolución ni cambiar el contrato. |
| 66 | **Decidido (12/11):** solo el **propietario** cancela y da excepciones. El administrador de la unidad no puede (`403`), pero su comisión se respeta siempre (#65). | Es la plata del propietario. |

## La 25: no-show, descuentos y extensión (13/11)

Los cambios de La 25 que entran el 14/11. La base los tiene desde la migración `20261113120000`. Cada uno se termina en su rama: `no-show`, `descuentos`, `extension-back` y `estadias-y-extension-front`.

| # | Decisión | Por qué |
|---|---|---|
| 67 | **Decidido (11/11, Rol 1): no-show.** Hay **24 hs desde el horario de check-in** de la unidad (el día del ingreso, en hora de Argentina) para registrar el ingreso (`PlazoIngreso`). Si nadie lo registró, la reserva pasa **sola** a `no_show`, con `no_show_en`. No hay una marca manual. Se trata igual que una cancelación del huésped con todo pagado (#62): **se retiene todo lo pagado** (la seña sola o la seña y el saldo), el propietario tiene **48 hs** desde `no_show_en` para dar una excepción (#64, #65), las noches se liberan (`no_show` no ocupa) y lo retenido se liquida. | La 25, mensaje 2: la reserva seguía confirmada, ocupando la unidad, y no se aplicaba ninguna retención. |
| 68 | Cada unidad tiene su **horario de check-in** (`unidades.hora_check_in`, 14:00 por defecto). | La regla del no-show necesita desde cuándo contar. |
| 69 | **Decidido (11/11): descuentos por estadía larga.** Cada unidad tiene **escalones** (`descuentos_estadia`: desde cuántas noches, al menos 2, y qué %, entre 0 y 100), que valen en todas las temporadas. Se aplica **el escalón más alto** que alcanza la estadía. `Estadia::calcular` devuelve `importe_sin_descuento`, `porcentaje_descuento` y `precio_total` ya con el descuento, redondeado a centavos con bcmath. La reserva guarda la foto (`importe_sin_descuento`, `porcentaje_descuento`) e `importe_total` **con el descuento**: de ahí salen la seña, el saldo y, por lo tanto, la retención. | La 25, mensaje 4: el sistema mostraba el precio sin descuento y se cobró de más. La retención sobre lo pagado responde la duda de Marisa. |
| 70 | **Decidido (11/11): extender la estadía.** Una extensión es una **reserva nueva vinculada** a la original (`extiende_reserva_id`), de las noches que siguen al egreso. Se pide con el **ingreso registrado y sin egreso**. Cada noche lleva su precio y el descuento de la **estadía completa** (`Estadia::calcular(..., exigirMinimo: false, nochesParaDescuento: total)`), y **no exige el mínimo de noches**. Se paga **entera, en un solo pago** (`porcentaje_sena` 100, sin saldo), con el mismo plazo que una seña. Pagada, **no se cancela**; pendiente, sí. | Reutiliza el flujo de reservar y pagar, y no cambia el contrato (#72). |
| 71 | **Decidido (12/11): la liquidación se sigue haciendo con el ingreso** (#25). La extensión se liquida **apenas se confirma su pago**: el ingreso de la original ya está registrado. Se descartó pasar todas las liquidaciones al egreso. | No cambia una regla que ya funciona y está probada. |
| 72 | **Ninguno de estos cambios toca el contrato.** La extensión se paga con `pagarSena` de su propio número de reserva, y lo retenido de un no-show sale con `liquidar`, como una cancelación. | El contrato está desplegado y verificado; cambiarlo obliga a redesplegar. |
| 73 | **Decidido (12/11): el propietario puede no devolver nada.** En una cancelada del huésped (o de la plataforma), además de dar la excepción, puede decidir **aplicar la política tal cual**: `POST /unidades/reservas/excepcion/renunciar`. Se anota `excepcion_en` con la fecha y `excepcion` en `NULL`. Desde ahí no puede dar una excepción, y la cancelada **se liquida enseguida**, sin esperar las 48 hs (`Liquidacion::CANCELADA_LISTA` mira `excepcion_en`). | Si el propietario no quiere devolver nada, esperar 48 hs solo atrasa su cobro. No necesita migración: el CHECK `chk_reservas_excepcion` ya lo permite. |
| 74 | **Decidido (12/11): 10 minutos para pagar la seña, y las expiradas se anotan solas.** `minutos_bloqueo_reserva` pasa a **10**. El huésped ve una **cuenta regresiva** en Mis reservas y en la pantalla de pago. Si no paga, la reserva pasa a **`expirada`**: `marcar-expiradas.php` lo anota en la base en las tareas frecuentes. El **huésped** la sigue viendo, con el aviso de que no pagó la seña a tiempo y un botón para volver a reservar; el **propietario** nunca la ve. Las pendientes viejas sin vencimiento pasaron a `expirada` con la migración del 14/11. | Pendientes del 11/11, punto 3: la base quedaba en `pendiente` hasta que alguien tocaba la reserva, y las pendientes viejas trababan sus noches para siempre. |

## Regla del saldo (20/11)

Plan de la entrega del 28/11: corrige lo que estaba en producción con la #23. Reemplaza el plazo de la #23 (3 días después del cobro) y la forma de los recordatorios (cada `horas_entre_recordatorios`, hasta `max_recordatorios_cobro`). La cancelación automática de la #23 sigue igual.

| # | Decisión | Por qué |
|---|---|---|
| 75 | **Decidido (20/11): el saldo se paga hasta el final del día de la `fecha_cobro`, sin días de gracia.** `CobroDelSaldo::limiteDePago` devuelve la fecha de cobro (nunca después del ingreso). Pasado ese día, `GET /pagos/saldo` (y `/pagos/grupo/saldo`) responde **409** y la tarea diaria de la mañana siguiente cancela la reserva con el tramo de menos de 15 días, como antes. Un pago firmado a tiempo que se confirma después de medianoche **se registra igual** (el ETH ya está en el contrato), y entonces el script ya no la cancela. **Pago total:** si se reserva con `dias_cobro_saldo` días o menos de anticipación (5), la fecha de cobro ya llegó, así que **se paga todo al reservar**: la seña es el total (`porcentaje_sena` 100, `monto_faltante` 0), como una extensión (#70). Lo calcula `Estadia::senaAlReservar`, que usan el detalle (`pago_total: true`), la reserva común y la grupal. Si se cancela una reserva de pago total, se trata **como con el saldo pagado (#62)**: no se devuelve nada, salvo la excepción del propietario; si cancela el propietario, se devuelve todo (#63). **Recordatorios:** en días fijos, **3 días antes, el día anterior y el mismo día** de la fecha de cobro (`CobroDelSaldo::AVISOS`), con la tarea diaria de las 6. Si un día no corrió, se manda el que corresponde a ese día, no los atrasados. En un grupo cuenta la fecha de cobro más temprana y sale un solo mail (#79). Todos los mails del saldo dicen "hasta las 23:59" y enlazan la guía "Cómo pagar". La migración `20261120180000_regla_del_saldo.php` borra `max_recordatorios_cobro` y `horas_entre_recordatorios`, que ya no se usan. | Con 3 días de gracia, la fecha que veía el huésped ("se cobra el…") no era la que importaba, y la cancelación caía cerca del ingreso. Con el pago total, quien reserva sobre la fecha nunca queda con un saldo que no llega a vencer. Tratar el pago total como el saldo pagado mantiene una sola regla: el que ya pagó todo en el tramo de menos de 15 días no recupera nada sin la excepción. |

## Reserva grupal (20/11)

Del mensaje 5 de la nota de relevamiento: Cacho alquila varias cabañas, de dueños distintos, a una misma familia. Las decisiones son de Valentino, del 20/11. El detalle de la API está en `docs/api/unidades-grupales.md` y `docs/api/reserva-grupal.md`. La #75 es la regla del saldo (sección anterior).

| # | Decisión | Por qué |
|---|---|---|
| 76 | **Se cambia el contrato para la reserva grupal** (deja de valer la #72 para este caso): `pagarSenaGrupal(ids, montos)` y `pagarSaldoGrupal(ids, montos)` pagan varias reservas en **una** transacción, todo o nada, hasta 10. Cada reserva queda anotada por separado, así que `devolver` y `liquidar` no cambian. Hay que **volver a desplegar** el contrato; las reservas del contrato anterior eran todas de prueba y se borran. | Cacho pidió una sola seña y un solo pago para todo el grupo. Con funciones grupales que anotan cada reserva aparte, la plata de propietarios distintos nunca se mezcla y cada unidad se devuelve y se liquida sola. |
| 77 | La **unidad grupal la arma el administrador**, con 2 a 10 unidades que administra, de la misma localidad, y solo con un título. El huésped la encuentra en la búsqueda armada **con las unidades libres** en sus fechas, que cumplen su mínimo de noches. Aparece si quedan al menos 2, si alcanzan para las personas y si **ninguna alcanza sola**. El huésped elige cuáles reservar. | Es Cacho quien conoce las cabañas que se alquilan juntas. Si una unidad está ocupada, el resto se sigue ofreciendo. Si una sola alcanza, le sirve una reserva común. |
| 78 | **Un solo huésped paga todo** y es a quien se le devuelve. La seña de todas las unidades se paga junta, con los **mismos 10 minutos** que una reserva común (#74). El saldo también se paga junto. Una unidad del grupo **no se paga sola**. | Pidió una sola seña y un solo pago. Con 24 horas, las unidades quedarían bloqueadas un día entero. |
| 79 | **Cada unidad se cancela por separado**, con su propia política, y la cancela el huésped que pagó. El saldo del grupo vence en la **fecha de cobro más temprana** de sus unidades (por si alguna cambió de fechas). Si no se paga, se **cancelan todas juntas**. Los recordatorios del saldo van en **un solo mail** con el total. | Cacho: "qué pasa si cancelan solo una de las tres". Como el saldo se paga en una transacción, tiene que tener una sola fecha. |
| 80 | El **ingreso, la liquidación, la extensión y el cambio de fechas son por unidad**, igual que en una reserva común. | Cada familia puede llegar otro día, o quedarse dos días más, sin tocar las demás unidades. Cada propietario cobra lo suyo con su propio ingreso. |

## Modificar fechas (30/11)

Plan de la entrega del 28/11 (RF-27, L2-17 y L2-66). El contrato de la API está en `docs/api/cambio-de-fechas.md` y la regla en `validacion/CambioDeFechas.php`.

| # | Decisión | Por qué |
|---|---|---|
| 81 | **Un cambio de fechas nunca devuelve plata.** Si lo ya pagado (seña, saldo y lo pagado en cambios anteriores) supera lo que cuesta la reserva con las fechas nuevas (el total nuevo más la retención, al reducir), el cambio responde **409** y no se hace. En la práctica pasa con el saldo ya pagado (o con el pago total de la #75): antes de pagar el saldo, la baja se descuenta del saldo pendiente. El campo `devolucion` de la API queda siempre en `"0.00"`. | `devolver` del contrato se puede llamar **una sola vez por reserva** (marca `devuelta`). Si un cambio devolviera la diferencia, después la cancelación del propietario (#63) o una excepción (#64) ya no podrían devolver nada en la red. Es coherente con la #62: con el saldo pago, no se devuelve. Decidido por Fede el 30/11. |
| 82 | **Lo que se paga en el momento va en una reserva de pago** vinculada (`reservas.cambio_de_reserva_id`, sin `grupo_id`), que se paga entera como su seña, como una extensión (#70). Sigue a la original: no aparece suelta en Mis reservas, la agenda, el calendario, las estadísticas ni el no-show; **se liquida con el ingreso** de la original; si la original se **cancela**, se cancela con ella (si cancela el propietario se le devuelve todo, #63; si no, queda retenida como el resto, que ya tiene el saldo cubierto); si es un **no-show**, también lo es. La original se liquida sobre lo que cobró en su propia reserva del contrato (`CambioDeFechas::importePropio`), así no queda "retenida por deuda". | El contrato guarda la plata por `reservaId` y no deja pagar un saldo dos veces (`SaldoYaPagado`): la diferencia no puede entrar en la reserva original. Tratarla como una extensión reusa el mismo pago, la misma liquidación y el mismo vencimiento. |
| 83 | Mientras un cambio **espera el pago**, el saldo de la original no se paga suelto (tampoco con el grupo): el cambio ya lo incluye. Si la reserva de pago vence, el cambio queda `vencido` y la original sigue como estaba. Al aplicarse un cambio que mueve la fecha de cobro, los **recordatorios del saldo vuelven a empezar** desde la fecha nueva. | Así el huésped no paga dos veces el mismo saldo, y los recordatorios se cuentan siempre desde la fecha de cobro vigente. |
| 84 | **Acortar la estadía aplica la política de cancelación sobre la seña entera** (reemplaza la retención proporcional a las noches liberadas). Si la estadía queda con **menos noches**, en las mismas fechas o en otras, se retiene el % del tramo de hoy sobre la seña pagada, como en una cancelación, y se suma a lo que hay que pagar con las fechas nuevas. **Tope:** nunca más de lo que se ahorra (total anterior − total nuevo), así acortar nunca cuesta más que no acortar. Con **las mismas noches o más** no hay retención: es solo un cambio de precio. Con el saldo pagado no se puede acortar (#81). | La cuenta proporcional era difícil de entender para el huésped, y mover y acortar a la vez esquivaba la retención. Así hay una sola regla, la misma que al cancelar, y el propietario cobra por las noches que le sacan. |
