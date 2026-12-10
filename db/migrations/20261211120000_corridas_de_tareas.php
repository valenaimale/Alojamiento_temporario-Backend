<?php

use Phinx\Migration\AbstractMigration;

// Cada corrida de cada tarea programada (scripts/tareas-programadas.php): cuándo empezó y terminó, cuánto tardó, con qué
// código salió y el final de lo que imprimió. Lo muestra el backoffice en "Estado del sistema" (observabilidad de los
// crons: si corren, si fallan y por qué) y se borra a los 30 días.
final class CorridasDeTareas extends AbstractMigration
{
    // Crea la tabla con los índices de la pantalla: la última corrida de cada grupo y de cada tarea
    public function change(): void
    {
        $this->table('corridas_de_tareas')
            ->addColumn('corrida', 'string', ['limit' => 16])                   // la misma para todas las tareas de una pasada del cron
            ->addColumn('grupo', 'string', ['limit' => 20])                     // frecuentes o diarias
            ->addColumn('tarea', 'string', ['limit' => 60])                     // el script, por ejemplo marcar-expiradas.php
            ->addColumn('empezo_en', 'datetime')                                // en UTC
            ->addColumn('termino_en', 'datetime', ['null' => true])             // null: está corriendo (o se cortó)
            ->addColumn('duracion_ms', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('codigo', 'integer', ['null' => true])                  // 0 = bien
            ->addColumn('salida', 'text', ['null' => true])                     // el final de lo que imprimió
            ->addIndex(['grupo', 'empezo_en'])
            ->addIndex(['tarea', 'empezo_en'])
            ->addIndex(['corrida'])
            ->create();
    }
}
