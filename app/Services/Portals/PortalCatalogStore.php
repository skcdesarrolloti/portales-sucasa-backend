<?php

namespace App\Services\Portals;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Guarda la lectura del catálogo: una fila por anuncio con su último estado, y una fila por cada cambio.
 * Repetir la lectura no duplica nada. Un fallo solo deja constancia: el último corte válido se conserva.
 */
class PortalCatalogStore
{
    private const TRACKED = ['code', 'operation', 'copies', 'sale_price', 'rent_price', 'admin_price', 'photos', 'boosted'];

    /** Un inventario que cae a menos de la mitad de golpe es más probable un fallo del portal que un retiro real. */
    private const MIN_FOR_DROP_CHECK = 20;

    public function store(string $portal, string $environment, array $result, DateTimeInterface $startedAt): array
    {
        return DB::transaction(function () use ($portal, $environment, $result, $startedAt): array {
            $existing = DB::table('portal_catalog_listings')->where(['portal' => $portal, 'environment' => $environment])
                ->get()->keyBy(fn ($row) => mb_strtolower($row->reference));
            $active = $existing->where('active', 1)->count();
            $found = count($result['listings']);
            if ($active >= self::MIN_FOR_DROP_CHECK && $found < $active / 2) {
                throw new RuntimeException("Lectura descartada: {$found} anuncios frente a {$active} de la anterior.");
            }

            $now = now();
            $status = $result['coverage'] === 'partial' || $result['failed'] > 0 ? 'partial' : 'ok';
            $readingId = DB::table('portal_catalog_readings')->insertGetId([
                'portal' => $portal, 'environment' => $environment, 'status' => $status,
                'coverage' => $result['coverage'], 'listings' => array_sum(array_column($result['listings'], 'copies')),
                'unique_references' => $found, 'failed_checks' => $result['failed'],
                'quota' => $result['quota'] !== null ? json_encode($result['quota'], JSON_UNESCAPED_UNICODE) : null,
                'started_at' => $startedAt, 'finished_at' => $now,
            ]);

            $summary = ['new' => 0, 'changed' => 0, 'removed' => 0, 'returned' => 0];
            $changes = [];
            $seen = [];
            $text = fn (mixed $value): ?string => $value === null ? null : mb_substr((string) $value, 0, 60);
            $change = function (int $id, string $field, mixed $old, mixed $new) use (&$changes, $readingId, $now, $text): void {
                $changes[] = ['listing_id' => $id, 'reading_id' => $readingId, 'field' => $field,
                    'old_value' => $text($old), 'new_value' => $text($new), 'changed_at' => $now];
            };

            foreach ($result['listings'] as $listing) {
                $key = mb_strtolower($listing['reference']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $row = $existing->get($key);
                if ($row === null) {
                    $id = DB::table('portal_catalog_listings')->insertGetId($listing + ['portal' => $portal, 'environment' => $environment,
                        'active' => true, 'first_seen_at' => $now, 'last_seen_at' => $now]);
                    $change($id, 'active', null, 1);
                    $summary['new']++;

                    continue;
                }
                $updates = ['last_seen_at' => $now];
                if (! $row->active) {
                    $updates += ['active' => true, 'removed_at' => null];
                    $change($row->id, 'active', 0, 1);
                    $summary['returned']++;
                }
                $changed = false;
                foreach (self::TRACKED as $field) {
                    $value = is_bool($listing[$field]) ? (int) $listing[$field] : $listing[$field];
                    // Un dato que esta vez no vino no borra el que ya se conocía.
                    if ($value === null || (string) $value === (string) $row->{$field}) {
                        continue;
                    }
                    $updates[$field] = $value;
                    $change($row->id, $field, $row->{$field}, $value);
                    $changed = true;
                }
                if ($listing['url'] !== null) {
                    $updates['url'] = $listing['url'];
                }
                $summary['changed'] += (int) $changed;
                DB::table('portal_catalog_listings')->where('id', $row->id)->update($updates);
            }

            $missing = array_flip(array_map('mb_strtolower', $result['missing']));
            // keep: el lector conoce todo el inventario y solo duda de esas referencias; lo demás que no vio ya no está.
            $keep = isset($result['keep']) ? array_flip(array_map('mb_strtolower', $result['keep'])) : null;
            foreach ($existing as $key => $row) {
                $gone = match (true) {
                    $result['coverage'] === 'complete' => ! isset($seen[$key]),
                    $keep !== null => ! isset($seen[$key]) && ! isset($keep[$key]),
                    default => isset($missing[$key]),
                };
                if (! $row->active || ! $gone) {
                    continue;
                }
                DB::table('portal_catalog_listings')->where('id', $row->id)->update(['active' => false, 'removed_at' => $now]);
                $change($row->id, 'active', 1, 0);
                $summary['removed']++;
            }
            foreach (array_chunk($changes, 500) as $chunk) {
                DB::table('portal_catalog_changes')->insert($chunk);
            }

            return ['status' => $status, 'coverage' => $result['coverage'], 'found' => $found] + $summary;
        });
    }

    public function fail(string $portal, string $environment, string $error, DateTimeInterface $startedAt): void
    {
        DB::table('portal_catalog_readings')->insert(['portal' => $portal, 'environment' => $environment, 'status' => 'error',
            'error' => mb_substr($error, 0, 300), 'started_at' => $startedAt, 'finished_at' => now()]);
    }
}
