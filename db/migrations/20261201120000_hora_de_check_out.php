<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

//El horario de salida de cada unidad (corrección del profesor): hasta ahora la unidad solo tenía hora_check_in
//(La25Sabado), con la que se mide el no-show, y el huésped no tenía dónde leer hasta qué hora podía quedarse.
//
//Va en unidades y no en reservas porque es una regla de la unidad, como el check-in: todas sus reservas salen a la
//misma hora. Por defecto, las 10:00, que es la hora que veníamos diciendo en la ayuda.
//Puede ser anterior a hora_check_in y está bien: se sale a la mañana y se entra a la tarde, para limpiar en el medio.
final class HoraDeCheckOut extends AbstractMigration
{
    //Agrega la columna (vendor/bin/phinx migrate)
    public function change(): void
    {
        $this->table('unidades')
            ->addColumn('hora_check_out', 'time', ['null' => false, 'default' => '10:00:00', 'after' => 'hora_check_in'])
            ->update();
    }
}
