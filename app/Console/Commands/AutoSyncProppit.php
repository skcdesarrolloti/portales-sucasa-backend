<?php

namespace App\Console\Commands;

use App\Models\Integration;
use App\Models\PropertySyncStatus;
use App\Services\Portals\PortalDriftReconciler;
use App\Services\Portals\PortalWorkQueue;
use App\Services\Portals\ProppitClient;
use App\Services\Portals\ProppitPropertyMapper;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

class AutoSyncProppit extends Command
{
    protected $signature = 'proppit:auto-sync
        {--limit= : Cantidad máxima de acciones a ejecutar}
        {--code=* : Código(s) específicos a procesar}
        {--retry-errors : Reintenta inmuebles en error si siguen públicos en WordPress}
        {--dry-run : Solo muestra qué haría, sin enviar a Proppit}
        {--force : Ejecuta aunque PROPPIT_AUTO_SYNC esté apagado}';

    protected $description = 'Publica, actualiza o despublica automáticamente inmuebles en Proppit según la tabla WP.';

    public function handle(ProppitClient $client, ProppitPropertyMapper $mapper): int
    {
        if (! config('portals.proppit.auto_sync') && ! $this->option('force')) {
            $this->info('Auto-sync de Proppit apagado. Actívalo con PROPPIT_AUTO_SYNC=true.');
            return self::SUCCESS;
        }

        $integration = Integration::where('slug', 'proppit')->first();
        if (! $integration) {
            $this->warn('No existe la integración proppit.');
            return self::SUCCESS;
        }

        $limit = max(1, (int) ($this->option('limit') ?: config('portals.proppit.auto_sync_limit', 20)));
        $dryRun = (bool) $this->option('dry-run');

        $token = null;
        if (! $dryRun) {
            $login = $client->token();
            $token = $login['data']['token'] ?? null;
            if (! ($login['ok'] ?? false) || ! $token) {
                $this->error('No fue posible iniciar sesión en Proppit. Revisa PROPPIT_CLIENT_ID y PROPPIT_CLIENT_SECRET.');
                return self::FAILURE;
            }
        }

        $codes = collect((array) $this->option('code'))
            ->map(fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values();

        $executed = 0;
        $summary = ['publish' => 0, 'update' => 0, 'pause' => 0, 'verified' => 0, 'error' => 0];
        if (! $dryRun) {
            $this->verifyPending($client, $integration->id, $token, $codes, $summary);
        }

        $retryErrors = (bool) $this->option('retry-errors');
        $queue = PortalWorkQueue::build($integration->id, 'production', $codes,
            fn (object $row, ?PropertySyncStatus $sync) => $this->decision($row, $sync, $retryErrors));

        foreach ($queue as $item) {
            if ($executed >= $limit) {
                break;
            }
            [$code, $property, $sync] = [$item->code, $item->property, $item->sync];
            $listingId = ProppitClient::listingId($sync?->last_response);
            $action = $item->action;
            $this->line("{$code}: {$action}");

            if ($dryRun) {
                $summary[$action]++;
                $executed++;
                continue;
            }

            try {
                if ($action === 'pause') {
                    $result = $client->deleteListing((string) $sync->external_id, $token, $listingId);
                    $syncStatus = ($result['ok'] ?? false) ? 'paused' : 'error';
                    $this->saveStatus(
                        $property->id,
                        $integration->id,
                        $syncStatus,
                        (string) $sync->external_id,
                        ['auto_action' => $action, 'response' => $result] + ($syncStatus === 'error' ? ['listing_id' => $listingId] : []),
                        $syncStatus === 'error' ? $this->errorMessage($result) : null
                    );
                    $summary[$syncStatus === 'error' ? 'error' : $action]++;
                    $executed++;
                    continue;
                }

                $mapped = $mapper->fromCode($code);
                $property = $mapped['property'];

                if ($mapped['errors']) {
                    $this->saveStatus(
                        $property->id,
                        $integration->id,
                        'error',
                        $mapped['payload']['referenceId'],
                        ['auto_action' => $action, 'listing_id' => $listingId, 'validation_errors' => $mapped['errors'], 'source' => $mapped['source']],
                        implode(' ', $mapped['errors'])
                    );
                    $summary['error']++;
                    $executed++;
                    continue;
                }

                if ($action === 'publish') {
                    $mapped['payload'] = $mapper->boostOnPublish($mapped['payload']);
                }

                $referenceId = (string) $mapped['payload']['referenceId'];
                $recovering = $sync?->sync_status === 'error';
                if ($recovering && str_contains((string) $sync->last_error, 'portal_hidden')) {
                    // Un destacado que excede el plan deja el anuncio oculto: se envía sin destacar.
                    $mapped['payload']['isBoosted'] = false;
                }
                $result = $client->saveListing($mapped['payload'], $token, $listingId);
                // Proppit acepta el anuncio y lo publica minutos después: se comprueba antes de darlo por publicado.
                $syncStatus = ! ($result['ok'] ?? false) ? 'error' : (($result['created'] ?? false) || $recovering ? 'pending' : 'synced');

                $this->saveStatus(
                    $property->id,
                    $integration->id,
                    $syncStatus,
                    $referenceId,
                    ['auto_action' => $action, 'response' => $result],
                    $syncStatus === 'error' ? $this->errorMessage($result) : null
                );

                if ($syncStatus !== 'error') {
                    $property->update(['status' => 'active', 'published_at' => $property->published_at ?: now()]);
                }

                $summary[$syncStatus === 'error' ? 'error' : $action]++;
                $executed++;
            } catch (Throwable $exception) {
                $executed++;
                $summary['error']++;
                $this->error("{$code}: {$exception->getMessage()}");
                $sync?->update(['sync_status' => 'error', 'last_error' => mb_substr($exception->getMessage(), 0, 2000),
                    'last_attempt_at' => now(), 'attempts' => $sync->attempts + 1]);
            }
        }

        $this->info("Listo Proppit. Publicar: {$summary['publish']} | Actualizar: {$summary['update']} | Despublicar: {$summary['pause']} | Comprobados: {$summary['verified']} | Errores: {$summary['error']}");

        return $summary['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Comprueba que los anuncios recién creados se vean de verdad en los portales. */
    protected function verifyPending(ProppitClient $client, int $integrationId, string $token, Collection $codes, array &$summary): void
    {
        $pending = PropertySyncStatus::query()->with('property')
            ->where(['integration_id' => $integrationId, 'environment' => 'production', 'sync_status' => 'pending'])
            ->whereNotNull('external_id')->where('last_attempt_at', '<=', now()->subMinutes(4))
            ->when($codes->isNotEmpty(), fn ($query) => $query->whereHas('property', fn ($properties) => $properties->whereIn('code', $codes->all())))
            ->oldest('updated_at')->limit(50)->get();

        foreach ($pending as $sync) {
            $result = $client->findListing((string) $sync->external_id, $token, ProppitClient::listingId($sync->last_response));
            $visibility = ProppitClient::visibility($result);
            $minutes = $sync->last_attempt_at->diffInMinutes(now(), true);
            // Proppit pide hasta 30 minutos para publicar; antes de eso solo se espera.
            $changes = match (true) {
                $visibility === 'published' => ['sync_status' => 'synced', 'last_error' => null, 'last_synced_at' => $sync->last_attempt_at],
                $visibility === 'hidden' && $minutes >= 30 => ['sync_status' => 'error', 'last_error' => PortalDriftReconciler::hiddenMessage()],
                in_array($visibility, ['missing', 'processing'], true) && $minutes >= 120 => ['sync_status' => 'error', 'last_error' => 'portal_missing: Proppit recibió el anuncio, pero no apareció después de dos horas.'],
                default => [],
            };
            $sync->fill($changes)->touch();
            $summary['verified'] += (int) ($visibility === 'published');
        }
    }

    protected function decision(stdClass $row, ?PropertySyncStatus $sync, bool $retryErrors = false): ?string
    {
        $isPublic = $this->isPublicStatus($row->estado);
        $current = $sync?->sync_status;

        if ($isPublic && in_array($current, ['pending', 'syncing'], true)) {
            return null;
        }

        if ($isPublic) {
            if (! $sync || in_array($current, ['paused', 'not_synced'], true)) {
                return 'publish';
            }

            if ($current === 'error') {
                return ($retryErrors || \App\Services\Portals\PortalSyncPolicy::retryError($row, $sync)) ? ($sync->external_id ? 'update' : 'publish') : null;
            }

            $modifiedAt = $this->wpModifiedAt($row);
            $lastSyncedAt = $sync->last_synced_at ?? $sync->updated_at;
            if ($current === 'synced' && (! $lastSyncedAt || ($modifiedAt && $modifiedAt->gt($lastSyncedAt)))) {
                return 'update';
            }

            return null;
        }

        if (! $sync?->external_id || ! in_array($current, ['synced', 'pending', 'syncing', 'error'], true)) {
            return null;
        }
        // Un retiro rechazado se reintenta cada hora, no en cada corrida.
        $waiting = $current === 'error' && data_get($sync->last_response, 'auto_action') === 'pause' && $sync->last_attempt_at?->gt(now()->subHour());

        return $waiting ? null : 'pause';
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

    protected function saveStatus(
        int $propertyId,
        int $integrationId,
        string $syncStatus,
        string $externalId,
        array $response,
        ?string $error
    ): void {
        $status = PropertySyncStatus::firstOrNew([
            'property_id' => $propertyId,
            'integration_id' => $integrationId,
            'environment' => 'production',
        ]);

        $status->fill([
            'sync_status' => $syncStatus,
            'external_id' => $externalId,
            'external_url' => $syncStatus === 'paused' ? null : $this->externalUrl($externalId),
            'last_response' => $response,
            'last_error' => $error,
            'last_attempt_at' => now(),
            'last_synced_at' => in_array($syncStatus, ['synced', 'paused'], true) ? now() : $status->last_synced_at,
            'attempts' => ((int) $status->attempts) + 1,
        ]);
        $status->save();
    }

    protected function externalUrl(string $externalId): ?string
    {
        $base = config('portals.proppit.public_url');

        return $base ? rtrim($base, '/').'/'.rawurlencode($externalId) : null;
    }

    protected function errorMessage(array $response): string
    {
        return substr(json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 2000);
    }
}
