<?php

namespace App\Console\Commands;

use App\Models\Integration;
use App\Models\PropertySyncStatus;
use App\Services\Portals\PortalCatalogReader;
use App\Services\Portals\PortalCatalogStore;
use App\Services\Portals\PortalDriftReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ReadPortalCatalog extends Command
{
    protected $signature = 'portals:read-catalog
        {--portal=* : Portal(es) a leer; sin él, todos los activos}
        {--dry-run : Consulta el portal y muestra el resultado, sin guardar}';

    protected $description = 'Lee el catálogo visible de cada portal y guarda sus cambios. No publica ni retira anuncios.';

    public function handle(PortalCatalogReader $reader, PortalCatalogStore $store, PortalDriftReconciler $drift): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! Schema::hasTable('portal_catalog_readings')) {
            $this->error('Faltan las tablas de lectura: ejecuta la migración 2026_12_21_000001.');

            return self::FAILURE;
        }
        $wanted = (array) $this->option('portal');
        $integrations = Integration::query()->active()->whereIn('slug', PropertySyncStatus::PORTALS)
            ->when($wanted, fn ($query) => $query->whereIn('slug', $wanted))->orderBy('order')->get();
        if ($integrations->isEmpty()) {
            $this->error('No hay un portal activo con ese nombre.');

            return self::FAILURE;
        }

        $failures = 0;
        foreach ($integrations as $integration) {
            $startedAt = now();
            $portal = $integration->slug;
            $environment = PropertySyncStatus::environmentFor($portal);
            try {
                $result = $reader->read($integration);
                if ($dryRun) {
                    $this->line("{$portal}: ".count($result['listings'])." referencias, cobertura {$result['coverage']}, "
                        .count($result['missing'])." negadas por el portal, {$result['failed']} sin comprobar. No se guardó nada.");

                    continue;
                }
                $saved = $store->store($portal, $environment, $result, $startedAt);
                $this->info("{$portal}: {$saved['found']} referencias ({$saved['coverage']}), {$saved['new']} nuevas, "
                    ."{$saved['changed']} con cambios, {$saved['removed']} retiradas, {$saved['returned']} de vuelta.");
                // Ciencuadras tiene su propia conciliación, cada 10 minutos.
                if (in_array($portal, ['fincaraiz', 'proppit'], true)) {
                    $fixed = $drift->apply($integration, $environment, $result, $startedAt);
                    $this->line("{$portal}: {$fixed['still_visible']} seguían visibles tras retirarlos y {$fixed['not_visible']} ya no se veían.");
                }
            } catch (Throwable $exception) {
                $failures++;
                report($exception);
                // Solo se guardan los mensajes propios: los del cliente HTTP pueden traer la petición completa.
                $message = $exception::class === RuntimeException::class
                    ? $exception->getMessage()
                    : 'Error inesperado: '.class_basename($exception).'.';
                if (! $dryRun) {
                    $store->fail($portal, $environment, $message, $startedAt);
                }
                $this->error("{$portal}: {$message} Se conserva la última lectura válida.");
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
