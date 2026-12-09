<?php

use Phinx\Migration\AbstractMigration;

// El centro de cada localidad, para que el mapa del listado arranque ahí cuando se busca en una localidad
// (aunque ninguna de sus unidades tenga el punto cargado). Las localidades que no están en la lista quedan sin centro.
final class CentroDeLasLocalidades extends AbstractMigration
{
    // Las coordenadas del centro de cada localidad de la carga inicial (aproximadas: alcanzan para centrar un mapa)
    private const CENTROS = [
        'Las Grutas'              => [-40.806400, -65.084400],
        'San Antonio Oeste'       => [-40.731400, -64.947800],
        'San Carlos de Bariloche' => [-41.133500, -71.310300],
        'Villa Gesell'            => [-37.263300, -56.973000],
        'Mar de las Pampas'       => [-37.326000, -57.022000],
        'Pinamar'                 => [-37.108000, -56.861000],
        'Mar del Plata'           => [-38.005500, -57.542600],
        'Mar de Ajó'              => [-36.722800, -56.677200],
        'Puerto Madryn'           => [-42.769200, -65.038500],
        'Villa Carlos Paz'        => [-31.424100, -64.497800],
        'San Martín de los Andes' => [-40.157200, -71.353400],
    ];

    // Agrega las dos columnas (opcionales) y completa las de la carga inicial
    public function up(): void
    {
        $this->table('localidades')
            ->addColumn('latitud', 'decimal', ['precision' => 9, 'scale' => 6, 'null' => true])
            ->addColumn('longitud', 'decimal', ['precision' => 9, 'scale' => 6, 'null' => true])
            ->update();
        $consulta = $this->getAdapter()->getConnection()->prepare('UPDATE localidades SET latitud = ?, longitud = ? WHERE nombre = ?');
        foreach (self::CENTROS as $nombre => [$latitud, $longitud]) {
            $consulta->execute([$latitud, $longitud, $nombre]);
        }
    }

    // Saca las dos columnas
    public function down(): void
    {
        $this->table('localidades')->removeColumn('latitud')->removeColumn('longitud')->update();
    }
}
