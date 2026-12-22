<?php

namespace App\Services\Portals;

use App\Models\Integration;
use App\Models\PropertySyncStatus;
use DateTimeInterface;

/**
 * Compara lo que el panel cree con lo que el portal muestra de verdad y corrige el registro local.
 * No envía nada al portal: la sincronización automática retira o vuelve a publicar en su siguiente corrida.
 */
class PortalDriftReconciler
{
    public function apply(Integration $integration, string $environment, array $result, DateTimeInterface $readAt): array
    {
        $visible = array_flip(array_map('strval', array_column($result['listings'], 'reference')));
        $gone = array_flip(array_map('strval', $result['missing']));
        $hidden = array_flip(array_map('strval', $result['hidden'] ?? []));
        $ids = $result['ids'] ?? [];
        $summary = ['still_visible' => 0, 'not_visible' => 0];

        PropertySyncStatus::query()->where(['integration_id' => $integration->id, 'environment' => $environment, 'portal_variant' => 'default'])
            ->whereNotNull('external_id')
            ->chunkById(200, function ($syncs) use ($integration, $result, $readAt, $visible, $gone, $hidden, $ids, &$summary): void {
                foreach ($syncs as $sync) {
                    $reference = trim((string) $sync->external_id);
                    if (isset($ids[$reference]) && ProppitClient::listingId($sync->last_response) !== $ids[$reference]) {
                        $sync->last_response = ['listing_id' => $ids[$reference]] + ($sync->last_response ?? []);
                    }
                    // Lo que cambió durante la lectura o después ya no se puede juzgar con ella.
                    if (! $sync->last_attempt_at || $sync->last_attempt_at->lt($readAt)) {
                        $absent = $result['coverage'] === 'complete' ? ! isset($visible[$reference]) : isset($gone[$reference]);
                        if ($sync->sync_status === 'paused' && isset($visible[$reference])) {
                            $sync->fill(['sync_status' => 'synced', 'last_error' => "{$integration->name} sigue mostrando este anuncio aunque figuraba como retirado."]);
                            $summary['still_visible']++;
                        } elseif ($sync->sync_status === 'synced' && $absent) {
                            $sync->fill(['sync_status' => 'error', 'attempts' => 0, 'last_error' => isset($hidden[$reference])
                                ? self::hiddenMessage()
                                : "portal_missing: {$integration->name} ya no muestra este anuncio. Se volverá a publicar si el inmueble sigue público."]);
                            $summary['not_visible']++;
                        }
                    }
                    if ($sync->isDirty()) {
                        $sync->save();
                    }
                }
            });

        return $summary;
    }

    public static function hiddenMessage(): string
    {
        return 'portal_hidden: Proppit guardó el anuncio, pero no lo muestra. Suele pasar cuando se superan los cupos de anuncios o de destacados del plan.';
    }
}
