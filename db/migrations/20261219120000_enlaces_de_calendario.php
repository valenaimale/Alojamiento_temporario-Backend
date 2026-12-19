<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

//El enlace iCal propio de cada unidad (la otra mitad de US3.5, RF-16): el propietario lo pega en Booking o Airbnb, que
//lo leen para bloquear allá las noches vendidas acá. Es público (esas plataformas no inician sesión), así que lo
//protege el token: 128 bits al azar, que se cambia si el enlace se filtra.
final class EnlacesDeCalendario extends AbstractMigration
{
    //Una fila por unidad que creó su enlace. Si se borra la unidad, se va su enlace.
    public function change(): void
    {
        $this->table('enlaces_calendario', ['id' => false, 'primary_key' => ['unidad_id']])
            ->addColumn('unidad_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('token', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('creado_en', 'datetime', ['null' => false])//UTC
            ->addIndex(['token'], ['unique' => true])
            ->addForeignKey('unidad_id', 'unidades', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
