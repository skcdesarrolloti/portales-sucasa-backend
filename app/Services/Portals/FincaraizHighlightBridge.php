<?php

namespace App\Services\Portals;

use App\Models\Integration;
use App\Models\PortalHighlightOrder;
use App\Models\PropertySyncStatus;
use App\Models\User;
use App\Services\WordPressHighlightService;
use DomainException;
use Illuminate\Support\Collection;
use RuntimeException;
use stdClass;

/**
 * Activa en Fincaraíz los destacados que se piden en el dashboard comercial.
 *
 * Un destacado gasta cupo contratado, así que:
 *  - la solicitud solo se da por hecha cuando el anuncio muestra el producto (assigned_products);
 *  - si no se sabe si el portal lo aplicó, queda en «review» y no se reenvía;
 *  - se comprueban el cupo del portal y el de quien lo pidió antes de enviar.
 * El contrato no documenta cómo quitar un producto: liberar un cupo aquí no lo retira del portal.
 */
class FincaraizHighlightBridge
{
    public const MARKETS = ['finca_raiz_silver', 'finca_raiz_gold', 'finca_raiz_black'];

    private const FEATURED = ['finca_raiz_silver' => '_DESTACADO_SILVER_', 'finca_raiz_gold' => '_DESTACADO_GOLD_', 'finca_raiz_black' => '_DESTACADO_BLACK_'];

    public function __construct(
        protected FincaraizClient $client,
        protected FincaraizPropertyMapper $mapper,
        protected WordPressHighlightService $highlights,
    ) {}

    /** Productos contratados con su cupo restante. Lanza un error si el portal no los informa. */
    public function products(array $settings): Collection
    {
        $response = $this->client->getClients((string) $settings['api_key']);
        $row = collect(($response['ok'] ?? false) ? data_get($response, 'data', []) : [])
            ->first(fn ($item) => is_array($item) && trim((string) ($item['id'] ?? '')) === trim((string) $settings['client_id']));
        if (! is_array($row['assignable_products'] ?? null)) {
            throw new RuntimeException('Fincaraíz no informó los productos contratados.');
        }

        return collect($row['assignable_products'])->filter(fn ($item) => is_array($item) && ! empty($item['identifier']))
            ->map(fn (array $item) => [
                'id' => $item['id'] ?? null,
                'name' => (string) ($item['name'] ?? $item['identifier']),
                'type' => strtoupper((string) ($item['type'] ?? '')),
                'identifier' => (string) $item['identifier'],
                'remaining' => is_numeric($item['remained_quota'] ?? null) ? max(0, (int) $item['remained_quota']) : 0,
            ])->values();
    }

    /** Producto del portal para un cupo interno, o null si no está contratado. */
    public function productFor(string $market, Collection $products): ?array
    {
        $featured = $products->first(fn (array $item) => $item['type'] === 'FEATURED' && $item['identifier'] === (self::FEATURED[$market] ?? null));
        if ($featured || $market !== 'finca_raiz_silver' || ! config('portals.fincaraiz.highlights.silver_as_turbo')) {
            return $featured;
        }
        $turbos = $products->where('type', 'TURBO');

        return $turbos->first(fn (array $item) => $item['remaining'] > 0) ?? $turbos->first();
    }

    /** Revisa lo ya enviado y envía lo pendiente. $report recibe (código, resultado, detalle). */
    public function run(array $settings, int $limit, bool $dryRun, array $codes, callable $report): array
    {
        $summary = ['confirmed' => 0, 'sent' => 0, 'waiting' => 0, 'review' => 0, 'skipped' => 0, 'failed' => 0];
        $note = function (string $code, string $result, string $detail) use (&$summary, $report): void {
            $summary[$result]++;
            $report($code, $result, $detail);
        };
        $products = $this->products($settings);

        if (! $dryRun) {
            PortalHighlightOrder::query()->whereIn('status', ['sending', 'sent'])
                ->when($codes, fn ($query) => $query->whereIn('code', $codes))
                ->oldest('updated_at')->limit(50)->get()
                ->each(fn (PortalHighlightOrder $order) => $note($order->code, ...$this->check($order, $settings, $products)));
        }

        $attempted = 0;
        foreach ($this->highlights->pendingFor(self::MARKETS, $codes) as $request) {
            if ($attempted >= $limit) {
                break;
            }
            [$result, $detail, $calledPortal] = $this->submit($request, $settings, $products, $dryRun);
            $attempted += $calledPortal ? 1 : 0;
            if ($result !== null) {
                $note((string) $request->codigo_inmueble, $result, $detail);
            }
        }

        return $summary;
    }

    /** @return array{0: ?string, 1: string, 2: bool} resultado, detalle y si se consultó el portal */
    protected function submit(stdClass $request, array $settings, Collection &$products, bool $dryRun): array
    {
        $code = (string) $request->codigo_inmueble;
        $market = (string) $request->portal;
        $order = $dryRun && ! \Illuminate\Support\Facades\Schema::hasTable('portal_highlight_orders') ? null
            : PortalHighlightOrder::query()->where('request_id', $request->id)->first();
        if ($order && ! ($order->status === 'failed' && $order->attempts < 3 && $order->updated_at->lte(now()->subDay()))) {
            return [null, '', false]; // En curso, por revisar, o fallado hace poco: no se vuelve a enviar.
        }

        $product = $this->productFor($market, $products);
        if (! $product) {
            return ['skipped', 'El contrato no incluye '.WordPressHighlightService::MARKETS[$market]['label'].'.', false];
        }
        $reserved = $dryRun ? 0 : PortalHighlightOrder::query()->whereIn('status', ['sending', 'sent', 'review'])
            ->where(['market' => $market, 'employee_id' => (string) $request->solicitado_por_id])->count();
        if ($problem = $this->highlights->completionProblem($request, $reserved)) {
            return ['skipped', $problem, false];
        }
        $sync = $this->sync($code);
        if ($sync?->sync_status !== 'synced' || ! $sync->external_id) {
            return ['skipped', 'El inmueble no está publicado en Fincaraíz.', false];
        }

        $listing = $this->client->getListing((string) $settings['api_key'], $sync->external_id, (string) $settings['client_id']);
        $row = $this->listingRow($listing);
        if ($row === null) {
            return ['skipped', 'Fincaraíz no entregó el anuncio; se reintenta en la próxima corrida.', true];
        }
        $attributes = ['code' => $code, 'market' => $market, 'employee_id' => (string) $request->solicitado_por_id,
            'listing_id' => $sync->external_id, 'product_type' => $product['type'], 'product_identifier' => $product['identifier']];

        if ($this->hasProduct($row, $product)) {
            if ($dryRun) {
                return ['confirmed', "Ya tiene {$product['name']} en el portal; solo se cerraría la solicitud.", true];
            }
            $order = $this->save($request->id, $attributes + ['status' => 'sent', 'message' => 'Ya estaba activo en el portal.', 'sent_at' => now()]);

            return [...$this->complete($order), true];
        }
        if ((int) ($row['status'] ?? 0) !== 4) {
            return ['skipped', 'El anuncio no está activo en Fincaraíz.', true];
        }
        if ($product['type'] === 'FEATURED' && $other = $this->otherFeatured($row, $product, $products)) {
            return ['skipped', "Ya tiene {$other} en el portal; revísalo antes de cambiarlo.", true];
        }
        if ($product['remaining'] < 1) {
            return ['skipped', "Sin cupo de {$product['name']} en Fincaraíz.", true];
        }

        $mapped = $this->mapper->map($code, $settings);
        if ($mapped['errors'] !== []) {
            return ['skipped', implode(' ', $mapped['errors']), true];
        }
        $this->spend($products, $product);
        if ($dryRun) {
            return ['sent', "Se activaría {$product['name']}.", true];
        }

        // Se registra antes de enviar: si el proceso se corta aquí, queda por revisar y no se gasta el cupo dos veces.
        $order = $this->save($request->id, $attributes + ['status' => 'sending', 'task_id' => null, 'message' => null,
            'attempts' => ($order?->attempts ?? 0) + 1, 'sent_at' => now()]);
        $result = $this->client->updateListing($sync->external_id, $mapped['payload'] + [
            'products' => [['type' => $product['type'], 'identifier' => $product['identifier']]],
        ], (string) $settings['api_key']);
        $taskId = data_get($result, 'data.task.id');
        if (! ($result['ok'] ?? false)) {
            // Un 4xx es un rechazo claro; con un corte o un 5xx no se sabe si el portal alcanzó a aplicarlo.
            $rejected = (int) ($result['status'] ?? 0) >= 400 && (int) ($result['status'] ?? 0) < 500;
            $order->update(['status' => $rejected ? 'failed' : 'sent', 'message' => $this->error($result['data'] ?? [])]);

            return [$rejected ? 'failed' : 'waiting', $order->message, true];
        }
        $order->update(['status' => 'sent', 'task_id' => is_string($taskId) ? $taskId : null]);

        return ['sent', "{$product['name']} enviado.", true];
    }

    /** @return array{0: string, 1: string} */
    protected function check(PortalHighlightOrder $order, array $settings, Collection $products): array
    {
        $product = $products->first(fn (array $item) => $item['type'] === $order->product_type && $item['identifier'] === $order->product_identifier)
            ?? ['id' => null, 'name' => $order->product_identifier, 'type' => $order->product_type, 'identifier' => $order->product_identifier];
        $row = $this->listingRow($this->client->getListing((string) $settings['api_key'], (string) $order->listing_id, (string) $settings['client_id']));
        if ($row !== null && $this->hasProduct($row, $product)) {
            return $this->complete($order);
        }
        $task = $order->task_id ? $this->client->getTask($order->task_id, (string) $settings['api_key']) : null;
        $content = data_get($task, 'data.task.content.0', []);
        if (($task['ok'] ?? false) && in_array('ERROR', [strtoupper((string) data_get($task, 'data.task.status')), strtoupper((string) data_get($content, 'status'))], true)) {
            $order->update(['status' => 'failed', 'message' => $this->error($task['data'])]);

            return ['failed', (string) $order->message];
        }
        if ($order->sent_at?->lte(now()->subHours(6))) {
            $order->update(['status' => 'review', 'message' => 'Fincaraíz no confirmó el destacado en 6 horas. Revísalo en la oficina virtual antes de repetirlo.']);

            return ['review', (string) $order->message];
        }
        $order->touch();

        return ['waiting', 'Fincaraíz aún no muestra el destacado.'];
    }

    /** @return array{0: string, 1: string} */
    protected function complete(PortalHighlightOrder $order): array
    {
        try {
            if ($this->highlights->requestIsPending((string) $order->request_id)) {
                $this->highlights->completeRequest((string) $order->request_id, new User(['name' => 'Sistema de portales']));
            }
        } catch (DomainException $exception) {
            $order->update(['status' => 'review', 'message' => mb_substr('Activo en el portal, pero no se pudo cerrar la solicitud: '.$exception->getMessage(), 0, 500)]);

            return ['review', (string) $order->message];
        }
        $order->update(['status' => 'confirmed', 'confirmed_at' => now(), 'message' => null]);

        return ['confirmed', 'Activo en Fincaraíz.'];
    }

    protected function hasProduct(array $listing, array $product): bool
    {
        return collect($listing['assigned_products'] ?? [])->contains(function ($item) use ($product): bool {
            $values = collect(is_array($item) ? \Illuminate\Support\Arr::dot($item) : [$item])->filter(fn ($value) => is_scalar($value))
                ->map(fn ($value) => mb_strtoupper(trim((string) $value)));

            return $values->contains(mb_strtoupper($product['identifier'])) || $values->contains(mb_strtoupper($product['name']));
        });
    }

    protected function otherFeatured(array $listing, array $product, Collection $products): ?string
    {
        foreach (self::FEATURED as $identifier) {
            if ($identifier === $product['identifier']) {
                continue;
            }
            $other = $products->firstWhere('identifier', $identifier) ?? ['name' => $identifier, 'identifier' => $identifier];
            if ($this->hasProduct($listing, $other)) {
                return $other['name'];
            }
        }

        return null;
    }

    protected function spend(Collection &$products, array $product): void
    {
        $products = $products->map(fn (array $item) => $item['type'] === $product['type'] && $item['identifier'] === $product['identifier']
            ? ['remaining' => $item['remaining'] - 1] + $item : $item);
    }

    protected function listingRow(array $response): ?array
    {
        if (! ($response['ok'] ?? false) || ! is_array($response['data'] ?? null)) {
            return null;
        }
        $data = $response['data'];
        $row = data_get($data, 'listing') ?? data_get($data, 'result') ?? data_get($data, 'results.0') ?? $data;
        $row = is_array($row) && array_is_list($row) ? ($row[0] ?? null) : $row;

        return is_array($row) && isset($row['status']) ? $row : null;
    }

    protected function sync(string $code): ?PropertySyncStatus
    {
        return PropertySyncStatus::query()->whereHas('property', fn ($query) => $query->where('code', $code))
            ->where('integration_id', Integration::where('slug', 'fincaraiz')->value('id'))
            ->where(['environment' => config('portals.fincaraiz.environment'), 'portal_variant' => 'default'])->first();
    }

    protected function save(mixed $requestId, array $attributes): PortalHighlightOrder
    {
        return PortalHighlightOrder::updateOrCreate(['request_id' => $requestId], $attributes);
    }

    protected function error(array $data): string
    {
        $text = data_get($data, 'task.content.0.error') ?? data_get($data, 'error') ?? $data;

        return mb_substr(is_string($text) ? $text : (string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500);
    }
}
