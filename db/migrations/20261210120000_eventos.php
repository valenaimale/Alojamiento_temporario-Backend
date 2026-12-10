<?php

use Phinx\Migration\AbstractMigration;

// El registro de eventos del negocio (App\Log\Evento): quién hizo qué y cuándo, para la pantalla "Actividad" del
// backoffice. Es distinto de los logs técnicos (App\Log\Log, en Railway): acá queda la historia de las reservas, los
// pagos y las cuentas.
//
// Sin claves foráneas a propósito: es un historial. Si mañana se borra una reserva de prueba o un usuario, el evento
// tiene que quedar igual (con el id que tenía), y no puede impedir ni arrastrar ese borrado.
final class Eventos extends AbstractMigration
{
    // Crea la tabla con los índices de los filtros de la pantalla (fecha, tipo, usuario, reserva)
    public function change(): void
    {
        $this->table('eventos')
            ->addColumn('creado_en', 'datetime')                                   // en UTC, como el resto de la base
            ->addColumn('tipo', 'string', ['limit' => 60])                         // reserva.creada, cuenta.inicio_sesion…
            ->addColumn('actor_id', 'integer', ['null' => true, 'signed' => false]) // quién lo hizo (null: el sistema o alguien sin sesión)
            ->addColumn('actor_rol', 'string', ['limit' => 20])                    // su rol, 'sistema' (un cron) o 'anonimo'
            ->addColumn('usuario_id', 'integer', ['null' => true, 'signed' => false]) // el usuario afectado, si lo hay
            ->addColumn('reserva_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('unidad_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('detalle', 'json', ['null' => true])                       // datos chicos: montos, motivo, fechas
            ->addColumn('request_id', 'string', ['limit' => 16, 'null' => true])   // el mismo de los logs de Railway
            ->addIndex(['creado_en'])
            ->addIndex(['tipo', 'creado_en'])
            ->addIndex(['actor_id', 'creado_en'])
            ->addIndex(['usuario_id', 'creado_en'])
            ->addIndex(['reserva_id', 'creado_en'])
            ->addIndex(['unidad_id', 'creado_en'])
            ->create();
    }
}
