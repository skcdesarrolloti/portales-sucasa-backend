<?php

namespace App\Services\Portals;

use App\Models\PropertySyncStatus;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Estado de las tareas automáticas, de la última lectura de cada portal y de los destacados. Solo consulta la base propia. */
class PortalHealth
{
    /** comando => [nombre, minutos sin correr para darla por atrasada] */
    public const TASKS = [
        'fincaraiz:auto-sync' => ['Finca Raíz: publicar, actualizar y retirar', 45],
        'ciencuadras:auto-sync' => ['Ciencuadras: publicar, actualizar y retirar', 45],
        'proppit:auto-sync' => ['Proppit: publicar, actualizar y retirar', 45],
        'ciencuadras:verify-pending' => ['Ciencuadras: comprobar pendientes', 90],
        'ciencuadras:reconcile-active' => ['Ciencuadras: comparar inventario', 60],
        'portals:highlights' => ['Finca Raíz: activar destacados', 60],
        'portals:tags' => ['Finca Raíz: poner etiquetas', 120],
        'proppit:sync-highlights' => ['Proppit: cerrar los ya superdestacados', 180],
        'highlights:expire' => ['Quitar destacados que ya terminaron', 180],
        'portals:contracts' => ['Contratos: calcular lo usado', 180],
        'portals:origins' => ['Primer canal de cada cliente', 1620],
        'portals:read-catalog' => ['Lectura diaria de los portales', 1620],
    ];

    private const NAMES = ['fincaraiz' => 'Finca Raíz', 'ciencuadras' => 'Ciencuadras', 'proppit' => 'Proppit', 'mercadolibre' => 'Mercado Libre'];

    public static function recordTask(ScheduledTaskFinished $event): void
    {
        if (! preg_match('/artisan[\'"]?\s+([\w:-]+)/', (string) $event->task->command, $match) || ! isset(self::TASKS[$match[1]])) {
            return;
        }
        try {
            Cache::forever('portal-task:'.$match[1], ['at' => now()->toIso8601String(), 'seconds' => (int) round($event->runtime), 'exit' => $event->task->exitCode]);
        } catch (Throwable $exception) {
            report($exception); // El registro es informativo: nunca debe frenar una tarea.
        }
    }

    public function summary(): array
    {
        return ['tasks' => $this->tasks(), 'portals' => $this->portals(), 'highlights' => $this->highlights()];
    }

    protected function tasks(): array
    {
        $off = ['portals:highlights' => ! config('portals.fincaraiz.highlights.auto'),
            'portals:tags' => ! config('portals.fincaraiz.tags.auto'),
            'proppit:sync-highlights' => ! config('portals.proppit.crms.sync'),
            'ciencuadras:reconcile-active' => ! config('portals.ciencuadras.auto_sync')];

        return collect(self::TASKS)->map(function (array $task, string $command) use ($off): array {
            $last = Cache::get('portal-task:'.$command);
            $at = is_array($last) ? Carbon::parse($last['at']) : null;

            return [
                'command' => $command,
                'name' => $task[0],
                'last_run_at' => $at?->toIso8601String(),
                'seconds' => $last['seconds'] ?? null,
                // Con errores: la tarea corrió, pero falló algún inmueble o portal. El detalle está en cada registro.
                'status' => match (true) {
                    $off[$command] ?? false => 'off',
                    $at === null => 'unknown',
                    $at->lt(now()->subMinutes($task[1])) => 'late',
                    ($last['exit'] ?? 0) !== 0 => 'with_errors',
                    default => 'ok',
                },
            ];
        })->values()->all();
    }

    protected function portals(): array
    {
        if (! Schema::hasTable('portal_catalog_readings')) {
            return [];
        }

        return collect(self::NAMES)->map(function (string $name, string $portal): array {
            $scope = ['portal' => $portal, 'environment' => PropertySyncStatus::environmentFor($portal)];
            $last = DB::table('portal_catalog_readings')->where($scope)->latest('id')->first();
            $valid = DB::table('portal_catalog_readings')->where($scope)->whereIn('status', ['ok', 'partial'])->latest('id')->first();
            $listings = DB::table('portal_catalog_listings')->where($scope)->where('active', true)->whereNotNull('code');

            return [
                'portal' => $portal,
                'name' => $name,
                'listings' => $valid?->listings,
                'read_at' => $this->date($valid?->finished_at),
                'stale' => ! $valid || Carbon::parse($valid->finished_at)->lt(now()->subHours(36)),
                'failed_checks' => (int) ($valid?->failed_checks ?? 0),
                'quota' => $valid?->quota ? json_decode($valid->quota, true) : null,
                'last_error' => $last?->status === 'error' ? $last->error : null,
                'last_error_at' => $last?->status === 'error' ? $this->date($last->finished_at) : null,
                // Solo Ciencuadras: en Mercado Libre dos avisos del mismo inmueble pueden ser arriendo y venta.
                'copies' => $portal === 'ciencuadras' && $valid ? (clone $listings)->count() - (clone $listings)->distinct()->count('code') : null,
            ];
        })->values()->all();
    }

    protected function highlights(): array
    {
        $orders = Schema::hasTable('portal_highlight_orders');

        return [
            'auto' => (bool) config('portals.fincaraiz.highlights.auto'),
            'counts' => $orders ? DB::table('portal_highlight_orders')->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all() : [],
            'attention' => $orders ? DB::table('portal_highlight_orders')->whereIn('status', ['review', 'failed'])->latest('updated_at')->limit(20)
                ->get(['code', 'market', 'status', 'attempts', 'message', 'updated_at'])
                ->map(fn ($row) => ['updated_at' => $this->date($row->updated_at)] + (array) $row)->all() : [],
        ];
    }

    private function date(?string $value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }
}
