<?php

namespace App\Console\Commands;

use App\Models\PropertySyncStatus;
use App\Services\Portals\CiencuadrasActiveProperties;
use Illuminate\Console\Command;

/**
 * Ciencuadras le agrega una «P» al código en cada actualización y, si existe una copia inactiva con el mismo código,
 * puede reactivar esa y dejar la otra publicada con los datos viejos. Por la API no se dejan retirar: hay que
 * desactivarlas en la zona privada. Este comando solo las lista.
 */
class ListCiencuadrasDuplicates extends Command
{
    protected $signature = 'ciencuadras:duplicates {--output= : Guarda la lista en un archivo CSV}';

    protected $description = 'Lista los inmuebles con más de un anuncio publicado en Ciencuadras y qué copia sobra.';

    public function handle(CiencuadrasActiveProperties $activeProperties): int
    {
        $duplicates = $activeProperties->duplicates(true);
        if ($duplicates === null) {
            $this->error('Ciencuadras no devolvió su inventario.');

            return self::FAILURE;
        }

        $current = PropertySyncStatus::query()
            ->join('properties', 'properties.id', '=', 'property_sync_statuses.property_id')
            ->join('integrations', 'integrations.id', '=', 'property_sync_statuses.integration_id')
            ->where('integrations.slug', 'ciencuadras')
            ->where('property_sync_statuses.environment', config('portals.ciencuadras.environment'))
            ->whereIn('properties.code', $duplicates->keys()->map(fn ($code) => (string) $code)->all())
            ->pluck('property_sync_statuses.external_id', 'properties.code');

        $rows = [];
        foreach ($duplicates as $code => $references) {
            $keep = $current[$code] ?? null;
            $kept = $references->filter(fn (string $reference) => $reference === $keep)->count();
            foreach ($references as $reference) {
                $rows[] = [(string) $code, $reference, match (true) {
                    $kept !== 1 => 'revisar',
                    $reference === $keep => 'conservar',
                    default => 'desactivar',
                }];
            }
        }

        $this->table(['Inmueble', 'Código en Ciencuadras', 'Qué hacer'], $rows);
        $this->info("Inmuebles repetidos: {$duplicates->count()}. Anuncios que sobran: ".(count($rows) - $duplicates->count()).'.');

        if ($output = $this->option('output')) {
            $file = fopen($output, 'w');
            fwrite($file, "\xEF\xBB\xBF");
            foreach ([['inmueble', 'codigo_ciencuadras', 'accion'], ...$rows] as $row) {
                fputcsv($file, $row, ';', '"', '\\');
            }
            fclose($file);
            $this->line("Lista guardada en {$output}");
        }

        return self::SUCCESS;
    }
}
