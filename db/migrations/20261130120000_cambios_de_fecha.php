<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

//Cambiar las fechas de una reserva (RF-27, L2-17, L2-66 y decisión #81 de docs/pagos-decisiones.md;
//contrato de la API en docs/api/cambio-de-fechas.md).
//  - cambios_de_fecha: cada cambio pedido, con las fechas y la plata de antes y de después. Guarda también los valores
//    nuevos que se aplican a la reserva (descuento, fecha de cobro y saldo), así un cambio que espera el pago se aplica
//    tal cual se cotizó cuando se confirma el pago.
//  - reservas.cambio_de_reserva_id: la reserva de pago de un cambio que se paga en el momento apunta a la original
//    (como extiende_reserva_id en una extensión, #70).
//Las claves de cambios_de_fecha se borran en cascada con la reserva: el cambio no tiene sentido sin ella (así
//ReservasSimuladas::borrar no tiene que conocer esta tabla).
final class CambiosDeFecha extends AbstractMigration
{
    //Crea la tabla y la columna (vendor/bin/phinx migrate)
    public function up(): void
    {
        $this->table('reservas')
            ->addColumn('cambio_de_reserva_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'extiende_reserva_id'])
            ->addIndex(['cambio_de_reserva_id'])
            ->addForeignKey('cambio_de_reserva_id', 'reservas', 'id')
            ->update();

        $this->table('cambios_de_fecha')
            ->addColumn('reserva_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('tipo', 'enum', ['values' => ['extender', 'reducir', 'correr'], 'null' => false])
            ->addColumn('ingreso_anterior', 'date', ['null' => false])
            ->addColumn('egreso_anterior', 'date', ['null' => false])
            ->addColumn('ingreso_nuevo', 'date', ['null' => false])
            ->addColumn('egreso_nuevo', 'date', ['null' => false])
            ->addColumn('importe_anterior', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('importe_nuevo', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('importe_sin_descuento_nuevo', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('porcentaje_descuento_nuevo', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false])
            ->addColumn('fecha_cobro_nueva', 'date', ['null' => false])
            ->addColumn('diferencia', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])//negativa si baja
            ->addColumn('retencion', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false, 'default' => 0])
            ->addColumn('devolucion', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false, 'default' => 0])
            ->addColumn('a_pagar', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false, 'default' => 0])
            ->addColumn('saldo_nuevo', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('reserva_pago_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('estado', 'enum', ['values' => ['pendiente_pago', 'aplicado', 'vencido'], 'null' => false])
            ->addColumn('creado_en', 'datetime', ['null' => false])
            ->addColumn('aplicado_en', 'datetime', ['null' => true])
            ->addIndex(['reserva_id'])
            ->addIndex(['reserva_pago_id'], ['unique' => true])
            ->addForeignKey('reserva_id', 'reservas', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('reserva_pago_id', 'reservas', 'id', ['delete' => 'CASCADE'])
            ->create();
        $this->execute(
            "ALTER TABLE cambios_de_fecha
             ADD CONSTRAINT chk_cambios_montos CHECK (retencion >= 0 AND devolucion >= 0 AND a_pagar >= 0 AND saldo_nuevo >= 0),
             ADD CONSTRAINT chk_cambios_pago CHECK (estado <> 'pendiente_pago' OR reserva_pago_id IS NOT NULL),
             ADD CONSTRAINT chk_cambios_aplicado CHECK (estado <> 'aplicado' OR aplicado_en IS NOT NULL)"
        );
    }

    //Lo deshace (vendor/bin/phinx rollback)
    public function down(): void
    {
        $this->table('cambios_de_fecha')->drop()->save();
        $this->table('reservas')
            ->dropForeignKey('cambio_de_reserva_id')
            ->removeIndex(['cambio_de_reserva_id'])
            ->removeColumn('cambio_de_reserva_id')
            ->update();
    }
}
