<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

//Saca la cuenta bancaria (cbu, alias, titular_cuenta) de propietarios y administradores.
//Se había dejado "para cobrar en pesos" (decisión #43 de docs/pagos-decisiones.md), pero nunca se usó:
//todo lo que se liquida se cobra en ETH en la billetera, y pedir un CBU que no sirve solo complicaba el registro.
//
//OJO al desplegar: el CI migra antes de subir el código, así que durante el deploy (un par de minutos) la versión
//vieja del back todavía nombra estas columnas: el registro de propietarios y el perfil pueden fallar en ese rato.
final class SacarCuentaBancaria extends AbstractMigration
{
    //Borra las tres columnas de las dos tablas (vendor/bin/phinx migrate)
    public function up(): void
    {
        foreach (['propietarios', 'administradores'] as $tabla) {
            $this->table($tabla)
                ->removeColumn('cbu')
                ->removeColumn('alias')
                ->removeColumn('titular_cuenta')
                ->update();
        }
    }

    //Deshace los cambios: vuelve a crear las columnas, vacías y opcionales, porque los datos borrados no se
    //pueden recuperar (vendor/bin/phinx rollback)
    public function down(): void
    {
        foreach (['propietarios', 'administradores'] as $tabla) {
            $this->table($tabla)
                ->addColumn('cbu', 'char', ['limit' => 22, 'null' => true, 'after' => 'domicilio_fiscal'])
                ->addColumn('alias', 'string', ['limit' => 20, 'null' => true, 'after' => 'cbu'])
                ->addColumn('titular_cuenta', 'string', ['limit' => 150, 'null' => true, 'after' => 'alias'])
                ->update();
        }
    }
}
