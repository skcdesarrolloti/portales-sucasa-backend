<?php

namespace App\Console\Commands;

use App\Services\Portals\PortalOrigins;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RefreshPortalOrigins extends Command
{
    protected $signature = 'portals:origins
        {--since= : Recalcula las tareas creadas desde esta fecha (AAAA-MM-DD). Por defecto, el 1 de enero del año en curso; en enero, del anterior}
        {--dry-run : Muestra el resumen sin guardar}';

    protected $description = 'Calcula por qué canal llegó primero cada búsqueda de arriendo o venta. No cambia tareas ni llamadas.';

    public function handle(PortalOrigins $origins): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $origins->ready()) {
            $this->info('Falta la tabla de orígenes (migración 2026_12_22_000003). No se guardó nada.');

            return self::SUCCESS;
        }
        $since = $this->option('since') ? Carbon::createFromFormat('Y-m-d', (string) $this->option('since'), 'America/Bogota')->startOfDay()
            : Carbon::now('America/Bogota')->subMonth()->startOfYear();
        $summary = $origins->refresh($since, $dryRun);
        $this->info(($dryRun ? 'Prueba, no se guardó nada. ' : '')."Confirmadas: {$summary['confirmed']} (otro canal llegó primero en {$summary['other_first']}) | Sin confirmar: {$summary['ambiguous']} | Sin contacto registrado: {$summary['pending']} | Cambiaron: {$summary['changed']}");

        return self::SUCCESS;
    }
}
