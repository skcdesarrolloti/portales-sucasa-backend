<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesFincaraizSettings;
use App\Services\Portals\FincaraizHighlightBridge;
use Illuminate\Console\Command;
use RuntimeException;

class SyncPortalHighlights extends Command
{
    use ResolvesFincaraizSettings;

    protected $signature = 'portals:highlights
        {--dry-run : Muestra los cupos y qué haría, sin enviar ni gastar nada}
        {--limit= : Máximo de destacados por corrida}
        {--code=* : Solo estos inmuebles}
        {--force : Ejecuta aunque FINCARAIZ_HIGHLIGHTS_AUTO esté apagado}';

    protected $description = 'Activa en Fincaraíz los destacados pedidos en el dashboard comercial y los marca cuando el portal los muestra.';

    private const LABELS = ['confirmed' => 'activo', 'sent' => 'enviado', 'waiting' => 'esperando', 'review' => 'por revisar', 'skipped' => 'omitido', 'failed' => 'falló'];

    public function handle(FincaraizHighlightBridge $bridge): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('portals.fincaraiz.highlights.auto') && ! $this->option('force')) {
            $this->info('Los destacados automáticos están apagados. Actívalos con FINCARAIZ_HIGHLIGHTS_AUTO=true.');

            return self::SUCCESS;
        }
        if (! $settings = $this->fincaraizSettings()) {
            $this->error('Falta la API key o el Client ID de Fincaraíz.');

            return self::FAILURE;
        }

        try {
            foreach ($bridge->products($settings) as $product) {
                $this->line("Cupo {$product['name']} ({$product['type']} {$product['identifier']}): {$product['remaining']} disponibles.");
            }
            $summary = $bridge->run($settings, max(1, (int) ($this->option('limit') ?: config('portals.fincaraiz.highlights.limit', 10))), $dryRun,
                array_map('strval', (array) $this->option('code')),
                fn (string $code, string $result, string $detail) => $this->line("{$code}: ".self::LABELS[$result].". {$detail}"));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info(($dryRun ? 'Prueba, no se envió nada. ' : '').collect($summary)->map(fn (int $count, string $key) => ucfirst(self::LABELS[$key]).": {$count}")->implode(' | '));

        return self::SUCCESS;
    }
}
