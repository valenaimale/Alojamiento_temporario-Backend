# infraestructura/ · `App\Infraestructura`

Lo que habla con afuera y no es una regla del negocio: la blockchain (`ClienteRpc`, `FirmaEthereum`, los firmadores y verificadores, reales y simulados).

- Los services lo reciben por el constructor, así en los tests se pasa la versión simulada.
- Hoy esas clases siguen en `validacion/`: se mudan acá en el último paso del plan de migración.

Detalle: [docs/arquitectura.md](../docs/arquitectura.md).
