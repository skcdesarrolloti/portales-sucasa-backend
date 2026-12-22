<?php

namespace App\Console\Commands;

use App\Services\HighlightPeriod;
use App\Services\WordPressHighlightService;
use Illuminate\Console\Command;

class ExpireHighlights extends Command
{
    protected $signature = 'highlights:expire {--dry-run : Solo muestra cuáles, sin cambiar nada}';

    protected $description = 'Quita la marca de los destacados que ya cumplieron su tiempo en Finca Raíz y Ciencuadras.';

    public function handle(WordPressHighlightService $highlights): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $ended = $highlights->expireFinished($dryRun);
        foreach ($ended as $row) {
            $this->line("{$row['code']}: {$row['market_label']} terminó el ".HighlightPeriod::day($row['ended_at']).". Inmueble: {$row['status']}.");
        }
        $this->info(($dryRun ? 'Prueba, no se cambió nada. ' : '').'Destacados terminados: '.count($ended).'.');

        return self::SUCCESS;
    }
}
