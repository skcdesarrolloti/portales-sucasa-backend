<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Portals\ProppitClient;
use App\Services\WordPressHighlightService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OutOfBoundsException;
use RuntimeException;

/**
 * Proppit no deja activar un superdestacado por API, pero sí dice cuáles lo están. Con eso se cierran solas las solicitudes
 * que alguien ya activó en su web y se devuelve el cupo de los que allá ya no lo tienen. No cambia nada en Proppit.
 */
class SyncProppitHighlights extends Command
{
    private const MARKET = 'proppit_promocionados';

    protected $signature = 'proppit:sync-highlights
        {--dry-run : Muestra qué cerraría y qué liberaría, sin cambiar nada}
        {--force : Ejecuta aunque PROPPIT_HIGHLIGHTS_SYNC esté apagado}';

    protected $description = 'Cierra las solicitudes de Proppit que ya están superdestacadas y libera las que ya no lo están.';

    public function handle(ProppitClient $client, WordPressHighlightService $highlights): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('portals.proppit.crms.sync') && ! $this->option('force')) {
            $this->info('Apagado. Actívalo con PROPPIT_HIGHLIGHTS_SYNC=true.');

            return self::SUCCESS;
        }
        try {
            $live = array_fill_keys($client->superboosted(), true);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Superdestacados en Proppit: '.count($live).'.');
        $system = new User(['name' => 'Sistema de portales']);
        [$closed, $released, $failed] = [0, 0, 0];

        foreach ($highlights->pendingFor([self::MARKET], []) as $request) {
            $code = (string) $request->codigo_inmueble;
            if (! isset($live[$code])) {
                continue;
            }
            $problem = $highlights->completionProblem($request);
            try {
                if ($problem === null && ! $dryRun) {
                    $highlights->completeRequest((string) $request->id, $system);
                }
            } catch (DomainException $exception) {
                $problem = $exception->getMessage();
            }
            $problem === null ? $closed++ : $failed++;
            $this->line($code.': '.($problem ?? 'ya está superdestacado; se cierra la solicitud.'));
        }

        // Por retirar: si el portal ya no lo muestra, vuelve el cupo.
        foreach ($live === [] ? [] : $highlights->toRemove(self::MARKET) as $row) {
            if (isset($live[(string) $row->codigo_inmueble])) {
                continue;
            }
            if (! $dryRun) {
                $highlights->markRemoved((int) $row->id, $system);
            }
            $this->line("{$row->codigo_inmueble}: ya se retiró de Proppit; vuelve el cupo.");
        }

        // Una lista vacía es más probable que sea un fallo que un portal sin ninguno: no se libera nada.
        foreach ($live === [] ? [] : $this->marked() as $row) {
            if (isset($live[$row->codigo])) {
                unset($live[$row->codigo]);

                continue;
            }
            if ((int) $row->desde > now()->subDay()->timestamp) {
                continue; // Recién marcado: puede que en el portal lo activen enseguida.
            }
            try {
                if (! $dryRun) {
                    $highlights->release((string) $row->codigo, $system, self::MARKET, true);
                }
                $released++;
                $this->line("{$row->codigo}: ya no está superdestacado en Proppit; se libera el cupo.");
            } catch (OutOfBoundsException $exception) {
                $failed++;
                $this->line("{$row->codigo}: {$exception->getMessage()}");
            }
        }
        $this->info(($dryRun ? 'Prueba, no se cambió nada. ' : '')."Cerradas: {$closed} | Liberadas: {$released} | Sin poder: {$failed} | En Proppit sin registrar aquí: ".max(0, count($live) - ($dryRun ? $closed : 0)).'.');

        return self::SUCCESS;
    }

    /** Inmuebles con la marca de Proppit y desde cuándo (última activación registrada). */
    private function marked(): iterable
    {
        $columns = WordPressHighlightService::MARKETS[self::MARKET];
        $latest = DB::connection('wordpress')->table('wp_jet_cct_inmuebles_destacados')->where($columns['history_column'], 'Si')
            ->selectRaw('id_inmueble, MAX(fecha) as fecha')->groupBy('id_inmueble');

        return DB::connection('wordpress')->table('wp_jet_cct_inmuebles as i')->leftJoinSub($latest, 'd', 'd.id_inmueble', '=', 'i.codigo')
            ->where('i.'.$columns['property_column'], 'Si')->selectRaw('i.codigo, COALESCE(d.fecha, i.fecha_destacado, 0) as desde')->orderBy('i._ID')->get();
    }
}
