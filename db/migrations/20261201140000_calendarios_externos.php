<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

//Sincronizar el calendario con Booking y Airbnb (US3.5, RF-16): el propietario pega el enlace iCal que le da
//cada plataforma y las tareas frecuentes bloquean acá las noches que allá están ocupadas.
//
//Los bloqueos siguen yendo a bloqueos_calendario, con motivo 'reserva_externa', que es para lo que está. Lo que
//hace falta sumarles es de qué calendario salieron (calendario_id) y qué evento son (uid_externo): sin eso no se
//puede volver a sincronizar sin duplicar bloqueos, ni borrar los de una reserva que allá se canceló, ni
//distinguirlos de los que cargó el propietario a mano, que no se tocan nunca.
final class CalendariosExternos extends AbstractMigration
{
    public function up(): void
    {
        $this->table('calendarios_externos')
            ->addColumn('unidad_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('nombre', 'string', ['limit' => 60, 'null' => false])              //"Booking", "Airbnb"
            ->addColumn('url', 'string', ['limit' => 500, 'null' => false])                //el enlace iCal
            ->addColumn('ultima_sincronizacion', 'datetime', ['null' => true])             //UTC; null si nunca anduvo
            ->addColumn('ultimo_error', 'string', ['limit' => 255, 'null' => true])        //qué pasó la última vez
            ->addColumn('ultimo_error_en', 'datetime', ['null' => true])
            ->addColumn('noches_bloqueadas', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('creado_por', 'integer', ['signed' => false, 'null' => false])     //queda como autor de los bloqueos
            ->addColumn('creado_en', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['unidad_id', 'url'], ['unique' => true])//el mismo calendario no se carga dos veces
            ->addForeignKey('unidad_id', 'unidades', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('creado_por', 'usuarios', 'id')
            ->create();

        //de qué calendario y de qué evento salió el bloqueo. NULL en los que cargó una persona a mano.
        //Si se borra el calendario se borran sus bloqueos: son suyos, y sin él no se pueden volver a sincronizar.
        $this->table('bloqueos_calendario')
            ->addColumn('calendario_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'detalle'])
            ->addColumn('uid_externo', 'string', ['limit' => 255, 'null' => true, 'after' => 'calendario_id'])
            ->addIndex(['calendario_id'])
            ->addForeignKey('calendario_id', 'calendarios_externos', 'id', ['delete' => 'CASCADE'])
            ->update();
    }

    public function down(): void
    {
        $this->table('bloqueos_calendario')
            ->dropForeignKey('calendario_id')
            ->removeColumn('calendario_id')
            ->removeColumn('uid_externo')
            ->update();
        $this->table('calendarios_externos')->drop()->save();
    }
}
