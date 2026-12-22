<?php

namespace App\Services\Portals;

use App\Models\Property;
use App\Models\PropertySyncStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Trabajo pendiente de un portal, de lo más urgente a lo menos: retiros, cambios de los funcionarios y reintentos.
 * Revisa todo el catálogo en cada corrida, así un retiro no espera a que le llegue el turno.
 */
class PortalWorkQueue
{
    /** Estado que se le da a un anuncio cuya ficha ya no existe en WordPress. Como no es público, se retira. */
    public const MISSING = 'Sin ficha';

    /** Más fichas perdidas que estas de golpe apunta a una falla de WordPress, no a retiros reales. */
    private const MAX_MISSING = 25;

    /**
     * @param  callable(object, ?PropertySyncStatus): ?string  $decide
     * @return Collection<int, object{code: string, row: object, property: ?Property, sync: ?PropertySyncStatus, action: string}>
     */
    public static function build(int $integrationId, string $environment, Collection $codes, callable $decide): Collection
    {
        $rows = DB::connection('wordpress')->table('wp_jet_cct_inmuebles')
            ->select(['codigo', 'estado', 'fecha_actualizacion', 'cct_modified'])
            ->where('cct_status', 'publish')
            ->when($codes->isNotEmpty(), fn ($query) => $query->whereIn('codigo', $codes->all()))
            ->orderByDesc('cct_modified')->get()
            ->filter(fn (object $row) => trim((string) $row->codigo) !== '')
            ->unique(fn (object $row) => trim((string) $row->codigo));
        $properties = Property::query()->whereIn('code', $rows->map(fn (object $row) => trim((string) $row->codigo))->all())
            ->get()->keyBy(fn (Property $property) => (string) $property->code);
        $syncs = PropertySyncStatus::query()->whereIn('property_id', $properties->pluck('id')->all())
            ->where(['integration_id' => $integrationId, 'environment' => $environment, 'portal_variant' => 'default'])
            ->get()->keyBy('property_id');

        return $rows->map(function (object $row) use ($properties, $syncs) {
            $code = trim((string) $row->codigo);
            $property = $properties->get($code);

            return (object) ['code' => $code, 'row' => $row, 'property' => $property, 'sync' => $property ? $syncs->get($property->id) : null];
        })
            ->concat($rows->isEmpty() && $codes->isEmpty() ? [] : self::missing($integrationId, $environment, $codes))
            ->each(fn (object $item) => $item->action = $decide($item->row, $item->sync))
            ->filter(fn (object $item) => $item->action !== null)
            ->sortBy([
                fn (object $a, object $b) => self::rank($a) <=> self::rank($b),
                fn (object $a, object $b) => ($a->sync?->last_attempt_at?->getTimestamp() ?? 0) <=> ($b->sync?->last_attempt_at?->getTimestamp() ?? 0),
            ])
            ->values();
    }

    /** Anuncios que el panel da por vivos y cuya ficha ya no está en WordPress. */
    public static function missing(int $integrationId, string $environment, Collection $codes): Collection
    {
        $items = PropertySyncStatus::query()->with('property')
            ->where(['integration_id' => $integrationId, 'environment' => $environment, 'portal_variant' => 'default'])
            ->whereIn('sync_status', ['synced', 'error', 'pending'])->whereNotNull('external_id')
            ->get()->filter(fn (PropertySyncStatus $sync) => $sync->property !== null
                && ($codes->isEmpty() || $codes->contains((string) $sync->property->code)));
        $present = DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('cct_status', 'publish')
            ->whereIn('codigo', $items->map(fn (PropertySyncStatus $sync) => (string) $sync->property->code)->all())
            ->pluck('codigo')->mapWithKeys(fn ($code) => [trim((string) $code) => true]);
        $items = $items->reject(fn (PropertySyncStatus $sync) => $present->has((string) $sync->property->code));
        if ($items->count() > self::MAX_MISSING) {
            Log::warning('Demasiados anuncios sin ficha en WordPress: no se retira ninguno.', ['total' => $items->count()]);

            return collect();
        }

        return $items->map(fn (PropertySyncStatus $sync) => (object) ['code' => (string) $sync->property->code,
            'row' => (object) ['codigo' => (string) $sync->property->code, 'estado' => self::MISSING, 'fecha_actualizacion' => null, 'cct_modified' => null],
            'property' => $sync->property, 'sync' => $sync])->values()->toBase();
    }

    private static function rank(object $item): int
    {
        return match (true) {
            $item->action === 'pause' => 0,
            $item->sync?->sync_status === 'error' => 2,
            default => 1,
        };
    }
}
