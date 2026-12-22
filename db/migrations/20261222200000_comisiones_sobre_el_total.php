<?php

use Phinx\Migration\AbstractMigration;

// RN-24, cambiada por el grupo el 22/12/2026: las comisiones se calculan siempre sobre el TOTAL cobrado, y el IVA es
// solo un dato para el propietario. El CHECK chk_liquidaciones_iva exigía base_comisiones + importe_iva = importe_cobrado
// (la base era el neto sin IVA), así que ya no deja guardar una liquidación nueva con IVA. Se reemplaza por uno que
// acepta las dos: la base y el IVA nunca pasan del total. Las liquidaciones viejas (base = neto) siguen siendo válidas,
// y el backend anterior puede seguir guardando mientras se despliega el nuevo.
// Usa up()/down() porque cambia un CHECK con SQL.
final class ComisionesSobreElTotal extends AbstractMigration
{
    // Cambia el CHECK por el que acepta la base sobre el total (vendor/bin/phinx migrate)
    public function up(): void
    {
        $this->execute(
            'ALTER TABLE liquidaciones
             DROP CHECK chk_liquidaciones_iva,
             ADD CONSTRAINT chk_liquidaciones_iva
             CHECK (importe_iva <= importe_cobrado AND base_comisiones <= importe_cobrado
                    AND (cobra_iva = 1 OR (importe_iva = 0 AND porcentaje_iva = 0)))'
        );
    }

    // Vuelve al CHECK anterior (vendor/bin/phinx rollback). Falla si ya hay liquidaciones con IVA y base sobre el total:
    // en ese caso hay que corregirlas antes, porque con la regla vieja no cierran.
    public function down(): void
    {
        $this->execute(
            'ALTER TABLE liquidaciones
             DROP CHECK chk_liquidaciones_iva,
             ADD CONSTRAINT chk_liquidaciones_iva
             CHECK (base_comisiones + importe_iva = importe_cobrado
                    AND (cobra_iva = 1 OR (importe_iva = 0 AND porcentaje_iva = 0)))'
        );
    }
}
