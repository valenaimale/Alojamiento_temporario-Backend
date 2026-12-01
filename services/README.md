# services/ · `App\Services`

Un service resuelve **un caso de uso** completo (pagar la seña, cancelar una reserva, liquidar): abre la transacción con `Conexion::enTransaccion`, trae y traba filas con los repositories, le pregunta a los models qué corresponde, llama a lo externo (la red, los mails) y guarda.

- Son **instancias**: lo externo (verificador de pagos, firmador, mails) entra por el constructor, con el real por defecto, así un test pasa el simulado.
- No leen `$_GET` ni `$_SESSION` ni responden HTTP: reciben valores ya validados y devuelven datos.
- Si una regla no deja seguir, lanzan `App\Exceptions\ErrorDeNegocio` y el Router la responde.

Detalle y ejemplos: [docs/arquitectura.md](../docs/arquitectura.md).
