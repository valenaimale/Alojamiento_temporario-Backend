<?php

use Phinx\Migration\AbstractMigration;

// Las notificaciones de la campanita: un aviso por usuario, que salen de los eventos del negocio
// (App\Validacion\Notificaciones). leida_en en null = sin leer.
//
// Sin claves foráneas, como eventos: es un historial y no puede impedir ni arrastrar el borrado de una reserva.
final class Notificaciones extends AbstractMigration
{
    // Crea la tabla con los índices de lo que pide la campanita: las de un usuario y cuántas no leyó
    public function change(): void
    {
        $this->table('notificaciones')
            ->addColumn('usuario_id', 'integer', ['signed' => false])          // a quién le llega
            ->addColumn('creada_en', 'datetime')                               // en UTC
            ->addColumn('titulo', 'string', ['limit' => 120])
            ->addColumn('mensaje', 'string', ['limit' => 300])
            ->addColumn('enlace', 'string', ['limit' => 200, 'null' => true]) // la pantalla del front, desde vistas/
            ->addColumn('reserva_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('evento_id', 'integer', ['null' => true, 'signed' => false]) // el evento del que salió
            ->addColumn('leida_en', 'datetime', ['null' => true])
            ->addIndex(['usuario_id', 'leida_en'])
            ->addIndex(['usuario_id', 'creada_en'])
            ->addIndex(['creada_en'])
            ->create();
    }
}
