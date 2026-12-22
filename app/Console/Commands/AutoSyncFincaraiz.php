<?php

namespace App\Console\Commands;

use App\Http\Controllers\Portal\FincaraizController;
use App\Models\Integration;
use App\Models\PortalCredential;
use App\Models\PropertySyncStatus;
use App\Services\Portals\PortalWorkQueue;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

class AutoSyncFincaraiz extends Command
{
    protected $signature = 'fincaraiz:auto-sync
        {--limit= : Cantidad máxima de acciones a ejecutar}
        {--code=* : Código(s) específicos a procesar}
        {--retry-errors : Reintenta inmuebles en error si siguen públicos}
        {--dry-run : Solo muestra qué haría, sin enviar a Fincaraíz}
        {--force : Ejecuta aunque la automatización esté apagada}';

    protected $description = 'Publica, actualiza, activa, verifica o retira inmuebles automáticamente en Fincaraíz.';

    public function handle(FincaraizController $controller): int
    {
        $integration = Integration::where('slug', 'fincaraiz')->first();
        if (! $integration) {
            $this->warn('No existe la integración Fincaraíz.');

            return self::SUCCESS;
        }

        $credentials = PortalCredential::query()
            ->where('integration_id', $integration->id)
            ->with('user')
            ->latest('updated_at')
            ->get();
        $credential = $this->preferredCredential($credentials);
        $enabled = (bool) data_get($credential?->data, 'auto_sync', config('portals.fincaraiz.auto_sync', false));
        if (! $enabled && ! $this->option('force')) {
            $this->info('Auto-sync de Fincaraíz apagado. Actívalo desde Integraciones → Fincaraíz → Configurar.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) ($this->option('limit')
            ?: data_get($credential?->data, 'auto_sync_limit', config('portals.fincaraiz.auto_sync_limit', 20))));
        $dryRun = (bool) $this->option('dry-run');
        $request = Request::create('/console/fincaraiz/auto-sync', 'POST');
        if ($credential?->user) {
            $request->setUserResolver(fn () => $credential->user);
        }

        $executed = 0;
        $summary = [
            'verify' => 0,
            'publish' => 0,
            'update' => 0,
            'recover' => 0,
            'activate' => 0,
            'pause' => 0,
            'skipped' => 0,
            'error' => 0,
        ];

        // Reserve at least half the run for catalog work, even if old tasks never finish.
        $pendingLimit = max(1, intdiv($limit, 2));
        $pending = PropertySyncStatus::query()
            ->where('integration_id', $integration->id)
            ->where('environment', config('portals.fincaraiz.environment'))
            ->where('portal_variant', 'default')
            ->where('sync_status', 'pending')
            ->with('property')
            ->oldest('last_attempt_at')
            ->when($this->option('code'), fn ($query) => $query->whereHas('property',
                fn ($properties) => $properties->whereIn('code', (array) $this->option('code'))))
            ->limit($pendingLimit)
            ->get();

        foreach ($pending as $sync) {
            if ($executed >= $pendingLimit || ! $sync->property) {
                continue;
            }

            $code = (string) $sync->property->code;
            if ($dryRun) {
                $this->line("{$code}: verify");
                $summary['verify']++;
                $executed++;

                continue;
            }

            if (! $this->invoke($controller, 'verify', $request, $code)) {
                $summary['error']++;
                $executed++;

                continue;
            }

            $summary['verify']++;
            $executed++;
            $fresh = $sync->fresh();
            if ($executed < $pendingLimit
                && $fresh?->sync_status === 'pending'
                && $fresh?->external_id
                && data_get($fresh->last_response, 'action') === 'activate_required') {
                $public = DB::connection('wordpress')->table('wp_jet_cct_inmuebles')
                    ->where('codigo', $code)->where('cct_status', 'publish')
                    ->get(['estado'])->contains(fn ($row) => $this->isPublicStatus($row->estado));
                $action = $public ? 'activate' : 'pause';
                if ($this->invoke($controller, $action, $request, $code)) {
                    $summary[$action]++;
                } else {
                    $summary['error']++;
                }
                $executed++;
            }
        }

        if ($executed < $limit) {
            $executed = $this->processCatalog(
                $controller,
                $request,
                $integration,
                $limit,
                $dryRun,
                $executed,
                $summary
            );
        }

        $this->info("Listo Fincaraíz. Verificar: {$summary['verify']} | Publicar: {$summary['publish']} | Actualizar: {$summary['update']} | Recuperar: {$summary['recover']} | Activar: {$summary['activate']} | Retirar: {$summary['pause']} | Omitidos: {$summary['skipped']} | Errores: {$summary['error']}");

        return $summary['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    protected function preferredCredential(Collection $credentials): ?PortalCredential
    {
        return $credentials->first(fn (PortalCredential $item) => (bool) data_get($item->data, 'auto_sync'))
            ?? $credentials->first();
    }

    protected function processCatalog(
        FincaraizController $controller,
        Request $request,
        Integration $integration,
        int $limit,
        bool $dryRun,
        int $executed,
        array &$summary
    ): int {
        $codes = collect((array) $this->option('code'))
            ->map(fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values();
        $retryErrors = (bool) $this->option('retry-errors');
        $queue = PortalWorkQueue::build($integration->id, (string) config('portals.fincaraiz.environment'), $codes,
            fn (object $row, ?PropertySyncStatus $sync) => $this->decision($row, $sync, $retryErrors));

        foreach ($queue as $item) {
            if ($executed >= $limit) {
                break;
            }
            [$code, $action] = [$item->code, $item->action];

            $this->line("{$code}: {$action}");
            if ($dryRun) {
                $summary[$action]++;
                $executed++;

                continue;
            }

            if ($this->invoke($controller, $action, $request, $code)) {
                $summary[$action]++;
            } else {
                $summary['error']++;
            }
            $executed++;
        }

        $this->line('En cola: '.$queue->count().'.');

        return $executed;
    }

    protected function decision(stdClass $row, ?PropertySyncStatus $sync, bool $retryErrors = false): ?string
    {
        $isPublic = $this->isPublicStatus($row->estado ?? null);
        $current = $sync?->sync_status;

        if (in_array($current, ['pending', 'syncing'], true)) {
            return null;
        }

        if ($isPublic) {
            if (! $sync || $current === 'not_synced') {
                return 'publish';
            }
            if ($current === 'paused') {
                return $sync->external_id ? 'activate' : 'publish';
            }
            if ($current === 'error') {
                return ($retryErrors || \App\Services\Portals\PortalSyncPolicy::retryError($row, $sync)) ? 'recover' : null;
            }

            $modifiedAt = $this->wpModifiedAt($row);
            $lastSyncedAt = $sync->last_synced_at ?? $sync->updated_at;

            return $current === 'synced' && $modifiedAt && (! $lastSyncedAt || $modifiedAt->gt($lastSyncedAt))
                ? 'update'
                : null;
        }

        // Un retiro rechazado se reintenta cada hora: en cada corrida le quitaba el turno a los demás.
        $waiting = $current === 'error' && $sync->last_attempt_at?->gt(now()->subHour())
            && data_get($sync->last_response, 'action') === 'pause';

        return $sync?->external_id && in_array($current, ['synced', 'error'], true) && ! $waiting ? 'pause' : null;
    }

    protected function invoke(FincaraizController $controller, string $action, Request $request, string $code): bool
    {
        try {
            $response = $controller->{$action}($request, $code);
            $data = $response->getData(true)['Datos'] ?? [];
            if ($response->getStatusCode() >= 400 || ($data['ok'] ?? true) === false) {
                $this->error("{$code}: ".($data['message'] ?? data_get($data, 'data.error') ?? 'Fincaraíz rechazó la acción.'));

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            $this->error("{$code}: {$exception->getMessage()}");
            $this->recordFailure($action, $code, $exception->getMessage());

            return false;
        }
    }

    /** Deja constancia del fallo; sin ella la misma acción volvería a encabezar la cola en cada corrida. */
    protected function recordFailure(string $action, string $code, string $message): void
    {
        $sync = PropertySyncStatus::query()->whereHas('property', fn ($query) => $query->where('code', $code))
            ->whereHas('integration', fn ($query) => $query->where('slug', 'fincaraiz'))
            ->where(['environment' => config('portals.fincaraiz.environment'), 'portal_variant' => 'default'])->first();
        $sync?->update(['last_error' => mb_substr($message, 0, 2000), 'last_attempt_at' => now(), 'attempts' => $sync->attempts + 1]
            + ($action === 'verify' ? [] : ['sync_status' => 'error', 'last_response' => ['action' => $action] + ($sync->last_response ?? [])]));
    }

    protected function isPublicStatus(?string $status): bool
    {
        $status = Str::ascii(strtolower(trim((string) $status)));

        return in_array($status, ['publico', 'publicado'], true);
    }

    protected function wpModifiedAt(stdClass $row): ?Carbon
    {
        return \App\Services\Portals\PortalSyncPolicy::modifiedAt($row);
    }

    protected function taskId(PropertySyncStatus $sync): ?string
    {
        $taskId = trim((string) (data_get($sync->last_response, 'task_id')
            ?: data_get($sync->last_response, 'portal.task.id')));

        return $taskId !== '' ? $taskId : null;
    }
}
