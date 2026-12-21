<?php

namespace App\Services\Portals;

use App\Models\Integration;
use App\Models\PortalCredential;
use App\Models\PropertySyncStatus;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Lee el catálogo visible de cada portal. Solo consulta: nunca publica, actualiza ni retira.
 *
 * Devuelve ['coverage', 'listings', 'missing', 'failed', 'quota']:
 *  - complete: el portal entregó todo su inventario; lo que no aparece ya no está.
 *  - partial: el listado no cuadra con lo que el portal dice tener; lo que no aparece no se da por retirado.
 *  - references: se consultó una por una cada referencia; missing son las que el portal dio por inactivas o inexistentes.
 */
class PortalCatalogReader
{
    public function __construct(
        protected CiencuadrasActiveProperties $ciencuadras,
        protected FincaraizClient $fincaraiz,
        protected MercadoLibreClient $mercadolibre,
        protected ProppitClient $proppit,
    ) {}

    public function read(Integration $integration): array
    {
        return match ($integration->slug) {
            'ciencuadras' => $this->ciencuadras(),
            'fincaraiz' => $this->fincaraiz($integration),
            'proppit' => $this->proppit($integration),
            'mercadolibre' => $this->mercadolibre($integration),
            default => throw new RuntimeException('Este portal no tiene lector de catálogo.'),
        };
    }

    protected function ciencuadras(): array
    {
        // El inventario incluye anuncios eliminados e inactivos: solo cuenta el estado individual de cada referencia.
        $inventory = $this->ciencuadras->verifiedInventory();
        if ($inventory === null) {
            throw new RuntimeException('Ciencuadras no devolvió su inventario.');
        }
        $total = $inventory['visible']->count() + $inventory['hidden']->count() + $inventory['unknown']->count();
        if ($inventory['unknown']->count() > $total * 0.1) {
            throw new RuntimeException("Ciencuadras no respondió el estado de {$inventory['unknown']->count()} de {$total} anuncios.");
        }
        $listings = $inventory['visible']->map(function (array $row) {
            $sale = $this->money($row['sellingPrice'] ?? null);
            $rent = $this->money($row['leasingFee'] ?? null);

            return $this->listing($row['propertyCode'], [
                'code' => $this->ciencuadras->sourceCode($row['propertyCode']),
                'operation' => [1 => 'sale', 2 => 'rent', 3 => 'both'][(int) ($row['transactionTypeId'] ?? 0)] ?? null,
                'sale_price' => $sale,
                'rent_price' => $rent,
                'admin_price' => $row['administrationValue'] ?? null,
            ]);
        });

        // Lo que salió del inventario tampoco se ve: se retira salvo las referencias que el portal no respondió.
        return $this->result('references', $listings, $inventory['hidden']->all(), $inventory['unknown']->count())
            + ['keep' => $inventory['unknown']->all()];
    }

    protected function fincaraiz(Integration $integration): array
    {
        $credentials = PortalCredential::query()->where('integration_id', $integration->id)->latest('updated_at')->get();
        $credential = $credentials->first(fn (PortalCredential $item) => (bool) data_get($item->data, 'auto_sync'))
            ?? $credentials->first();
        $apiKey = trim((string) ($credential?->access_token ?: config('portals.fincaraiz.api_key')));
        $clientId = trim((string) (data_get($credential?->data, 'client_id') ?: config('portals.fincaraiz.client_id')));
        if ($apiKey === '' || $clientId === '') {
            throw new RuntimeException('Falta la API key o el Client ID de Fincaraíz.');
        }

        $clients = $this->fincaraiz->getClients($apiKey);
        $client = collect(($clients['ok'] ?? false) ? data_get($clients, 'data', []) : [])
            ->first(fn ($item) => is_array($item) && trim((string) ($item['id'] ?? '')) === $clientId);
        $quota = $client ? [
            'contracted' => $this->integer($client['initial_quota'] ?? null),
            'used' => $this->integer($client['used_quota'] ?? null),
            'remaining' => $this->integer($client['remained_quota'] ?? null),
        ] : null;

        $rows = collect();
        $total = 0;
        for ($page = 1; $page <= 100; $page++) {
            $response = $this->fincaraiz->listListings($apiKey, $clientId, $page, 100);
            if (! ($response['ok'] ?? false) || ! is_array(data_get($response, 'data.results'))) {
                throw new RuntimeException("Fincaraíz no entregó la página {$page} del listado.");
            }
            $total = max($total, (int) data_get($response, 'data.count', 0));
            $rows = $rows->concat(collect(data_get($response, 'data.results'))->filter(fn ($row) => is_array($row)));
            if (! data_get($response, 'data.next')) {
                break;
            }
        }

        $references = $this->knownReferences($integration, 'fincaraiz');
        $listings = $rows->filter(fn (array $row) => (int) ($row['status'] ?? -1) === 4 && ! empty($row['id']))
            ->keyBy(fn (array $row) => trim((string) $row['id']))
            ->map(function (array $row, $id) use ($references) {
                $offer = (string) ($row['offer'] ?? '');
                $operation = $offer === '' ? null : ($offer === 'sell' ? 'sale' : 'rent');
                $code = $row['external_code'] ?? $row['externalCode'] ?? $row['integrator_code'] ?? $references->get((string) $id);

                return $this->listing((string) $id, [
                    'code' => is_scalar($code) ? $code : null,
                    'operation' => $operation,
                    'sale_price' => $operation === 'sale' ? ($row['price'] ?? null) : null,
                    'rent_price' => $operation === 'rent' ? ($row['price'] ?? null) : null,
                    'admin_price' => data_get($row, 'administration.price'),
                    'photos' => is_array($row['photos'] ?? null) ? count($row['photos']) : null,
                ]);
            });
        // GET /listing no siempre trae todos los avisos que ocupan cupo: solo es completo si los números cuadran.
        $complete = $rows->count() >= $total && isset($quota['used']) && $listings->count() >= $quota['used'];

        return $this->result($complete ? 'complete' : 'partial', $listings, quota: $quota);
    }

    protected function proppit(Integration $integration): array
    {
        $login = $this->proppit->token();
        $token = data_get($login, 'data.token');
        if (! ($login['ok'] ?? false) || ! is_string($token) || $token === '') {
            throw new RuntimeException('No fue posible iniciar sesión en Proppit.');
        }

        // Proppit no ofrece un listado: se consulta cada referencia conocida, también las que ya se dieron por retiradas.
        $references = $this->knownReferences($integration, 'proppit');
        $ids = $references->keys()->map(fn ($key) => (string) $key)->all();
        $listings = collect();
        $missing = [];
        $failed = 0;
        foreach ($this->proppit->getAds($ids, $token, 8) as $reference => $response) {
            $reference = (string) $reference;
            // El cliente responde ok aunque el portal devuelva un error: manda el código HTTP.
            $status = (int) ($response['status'] ?? 0);
            $data = data_get($response, 'data.data', data_get($response, 'data'));
            if (in_array($status, [404, 410], true)) {
                $missing[] = $reference;

                continue;
            }
            if ($status < 200 || $status >= 300 || ! is_array($data) || ! is_array($data['operations'] ?? null)) {
                $failed++;

                continue;
            }
            $state = strtolower((string) (is_scalar($data['status'] ?? null) ? $data['status'] : ''));
            if (($data['active'] ?? null) === false || in_array($state, ['inactive', 'paused', 'deleted', 'closed', 'disabled'], true)) {
                $missing[] = $reference;

                continue;
            }
            $prices = collect($data['operations'])->filter(fn ($item) => is_array($item))
                ->mapWithKeys(fn (array $item) => [($item['type'] ?? '') === 'sell' ? 'sale' : 'rent' => data_get($item, 'price.value')]);
            $pictures = data_get($data, 'multimedia.pictures');
            $listings->push($this->listing($reference, [
                'code' => $references->get($reference),
                'operation' => $prices->count() > 1 ? 'both' : $prices->keys()->first(),
                'sale_price' => $prices->get('sale'),
                'rent_price' => $prices->get('rent'),
                'admin_price' => data_get($data, 'property.communityFees.value', data_get($data, 'communityFees.value')),
                'photos' => is_array($pictures) ? count($pictures) : null,
                'boosted' => isset($data['isBoosted']) ? (bool) $data['isBoosted'] : null,
            ]));
        }

        return $this->result('references', $listings, $missing, $failed);
    }

    protected function mercadolibre(Integration $integration): array
    {
        $credential = PortalCredential::query()->where([
            'integration_id' => $integration->id,
            'account_key' => config('portals.mercadolibre.account_key'),
        ])->first();
        if (! $credential) {
            throw new RuntimeException('La cuenta de Mercado Libre no está conectada.');
        }

        $ids = collect();
        $offset = 0;
        do {
            $response = $this->mercadolibre->sellerItems($credential, 'active', $offset, 50);
            if (! ($response['ok'] ?? false) || ! is_array(data_get($response, 'data.results'))) {
                throw new RuntimeException('Mercado Libre no entregó el listado de anuncios.');
            }
            $page = collect(data_get($response, 'data.results'))->map(fn ($id) => trim((string) $id))->filter();
            $ids = $ids->concat($page);
            $total = (int) data_get($response, 'data.paging.total', $ids->count());
            $offset += 50;
        } while ($page->isNotEmpty() && $ids->count() < $total && $offset < 10000);
        $ids = $ids->unique()->values();

        $known = PropertySyncStatus::query()->where('integration_id', $integration->id)
            ->where('environment', PropertySyncStatus::environmentFor('mercadolibre'))
            ->whereNotNull('external_id')->with('property:id,code')->get()->keyBy('external_id');
        $details = $ids->chunk(20)->flatMap(function (Collection $chunk) use ($credential) {
            $response = $this->mercadolibre->getItems($chunk->values()->all(), $credential);

            return collect(($response['ok'] ?? false) && is_array($response['data'] ?? null) ? $response['data'] : [])
                ->filter(fn ($row) => (int) data_get($row, 'code') === 200)
                ->mapWithKeys(fn ($row) => [(string) data_get($row, 'body.id') => data_get($row, 'body')]);
        });
        $listings = $ids->map(function (string $id) use ($known, $details) {
            $item = $details->get($id, []);
            $variant = $known->get($id)?->portal_variant;
            $operation = in_array($variant, ['sale', 'rent'], true) ? $variant : null;

            return $this->listing($id, [
                'code' => $known->get($id)?->property?->code,
                'operation' => $operation,
                'sale_price' => $operation === 'sale' ? ($item['price'] ?? null) : null,
                'rent_price' => $operation === 'rent' ? ($item['price'] ?? null) : null,
                'photos' => is_array($item['pictures'] ?? null) ? count($item['pictures']) : null,
                'url' => $item['permalink'] ?? null,
            ]);
        });
        $packages = $this->mercadolibre->packages($credential);

        return $this->result(
            $ids->count() >= $total ? 'complete' : 'partial',
            $listings,
            failed: max(0, $ids->count() - $details->count()),
            quota: ($packages['ok'] ?? false) ? ['packages' => $this->packages($packages['data'] ?? [])] : null,
        );
    }

    protected function packages(mixed $data): array
    {
        $list = is_array($data) ? (array_is_list($data) ? $data : ($data['results'] ?? $data['packages'] ?? [$data])) : [];

        return collect($list)->filter(fn ($pack) => is_array($pack))->map(fn (array $pack) => [
            'id' => $pack['id'] ?? $pack['promotion_pack_id'] ?? null,
            'name' => $pack['description'] ?? $pack['name'] ?? null,
            'status' => $pack['status'] ?? null,
            'starts_at' => $pack['date_start'] ?? null,
            'expires_at' => $pack['date_expires'] ?? null,
            'details' => collect($pack['listing_details'] ?? [])->filter(fn ($row) => is_array($row))->map(fn (array $row) => [
                'type' => $row['listing_type_id'] ?? null,
                'contracted' => $this->integer($row['available_listings'] ?? null),
                'used' => $this->integer($row['used_listings'] ?? null),
                'remaining' => $this->integer($row['remaining_listings'] ?? null),
            ])->values()->all(),
        ])->values()->all();
    }

    /** Referencia del portal => código SKC, según el registro del panel. */
    protected function knownReferences(Integration $integration, string $portal): Collection
    {
        return PropertySyncStatus::query()->where('integration_id', $integration->id)
            ->where('environment', PropertySyncStatus::environmentFor($portal))
            ->whereNotNull('external_id')->with('property:id,code')->get()
            ->mapWithKeys(fn (PropertySyncStatus $row) => [trim((string) $row->external_id) => $row->property?->code])
            ->reject(fn ($code, $reference) => (string) $reference === '');
    }

    protected function listing(string $reference, array $values): array
    {
        $code = trim((string) ($values['code'] ?? ''));

        return [
            'reference' => $reference,
            'code' => $code !== '' ? mb_substr($code, 0, 60) : null,
            'operation' => $values['operation'] ?? null,
            'copies' => $values['copies'] ?? 1,
            'sale_price' => $this->money($values['sale_price'] ?? null),
            'rent_price' => $this->money($values['rent_price'] ?? null),
            'admin_price' => $this->money($values['admin_price'] ?? null),
            'photos' => $values['photos'] ?? null,
            'boosted' => $values['boosted'] ?? null,
            'url' => isset($values['url']) ? mb_substr((string) $values['url'], 0, 500) : null,
        ];
    }

    protected function result(string $coverage, Collection $listings, array $missing = [], int $failed = 0, ?array $quota = null): array
    {
        return ['coverage' => $coverage, 'listings' => $listings->values()->all(), 'missing' => $missing,
            'failed' => $failed, 'quota' => $quota];
    }

    protected function money(mixed $value): ?int
    {
        return is_numeric($value) && $value > 0 ? (int) round((float) $value) : null;
    }

    protected function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
