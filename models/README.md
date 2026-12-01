# models/ · `App\Models`

Un model representa **una cosa del negocio** (una reserva, una liquidación) y sabe sus reglas: qué puede hacer y qué cuentas le corresponden.

- Clases con propiedades `readonly`, armadas desde una fila con `Modelo::desdeFila($fila)`.
- Código puro: **no** tocan la base, la red ni el reloj. La fecha de hoy se les pasa.
- Se prueban con tests unitarios, sin base.

Detalle y ejemplos: [docs/arquitectura.md](../docs/arquitectura.md).
