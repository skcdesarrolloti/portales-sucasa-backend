<?php

namespace App\Console\Commands;

use App\Services\Portals\PortalContracts;
use Illuminate\Console\Command;

class RefreshPortalContracts extends Command
{
    protected $signature = 'portals:contracts';

    protected $description = 'Calcula cuánto se ha usado de cada contrato con los portales. Solo consulta la base propia.';

    public function handle(PortalContracts $contracts): int
    {
        if (! $contracts->ready()) {
            $this->info('Falta la tabla de contratos (migración 2026_12_22_000001).');

            return self::SUCCESS;
        }
        $this->info('Contratos calculados: '.$contracts->refresh().'.');

        return self::SUCCESS;
    }
}
