<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesFincaraizSettings;
use App\Services\Portals\FincaraizTagBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class SyncPortalTags extends Command
{
    use ResolvesFincaraizSettings;

    protected $signature = 'portals:tags
        {--dry-run : Muestra el cupo y qué etiquetas pondría, sin enviar ni gastar nada}
        {--limit= : Máximo de etiquetas por corrida}
        {--code=* : Solo estos inmuebles}
        {--force : Ejecuta aunque FINCARAIZ_TAGS_AUTO esté apagado}';

    protected $description = 'Pone en Fincaraíz las etiquetas Oportunidad y Negociable de los inmuebles que las tienen en su ficha.';

    private const LABELS = ['confirmed' => 'puesta', 'sent' => 'enviada', 'waiting' => 'esperando', 'review' => 'por revisar', 'skipped' => 'omitida', 'failed' => 'falló'];

    public function handle(FincaraizTagBridge $bridge): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('portals.fincaraiz.tags.auto') && ! $this->option('force')) {
            $this->info('Las etiquetas automáticas están apagadas. Actívalas con FINCARAIZ_TAGS_AUTO=true.');

            return self::SUCCESS;
        }
        if (! $dryRun && ! Schema::hasTable('portal_tag_orders')) {
            $this->info('Falta la tabla de etiquetas (migración 2026_12_22_000002). No se envió nada.');

            return self::SUCCESS;
        }
        if (! $settings = $this->fincaraizSettings()) {
            $this->error('Falta la API key o el Client ID de Fincaraíz.');

            return self::FAILURE;
        }

        try {
            foreach ($bridge->products($settings)->where('type', FincaraizTagBridge::TYPE) as $product) {
                $this->line("Cupo {$product['name']} ({$product['identifier']}): {$product['remaining']} disponibles.");
            }
            $summary = $bridge->run($settings, max(1, (int) ($this->option('limit') ?: config('portals.fincaraiz.tags.limit', 10))), $dryRun,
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
