<?php

namespace App\Services\Portals;

use App\Services\HighlightPeriod;
use App\Services\WordPressHighlightService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Contratos con los portales: qué se pagó, hasta cuándo y cuánto se ha usado de cada producto.
 * Lo usado sale de la lectura diaria del portal cuando lo informa. Si no, de lo último que alguien vio en su web más lo que se
 * registró aquí después. Lo que no se sabe queda en null, nunca en cero.
 */
class PortalContracts
{
    private const TIMEZONE = 'America/Bogota';

    /** Cómo se gasta: cada mes, una sola vez en todo el contrato, o a la vez (el cupo vuelve al quitarlo). */
    public const CYCLES = ['month', 'contract', 'simultaneous'];

    /** Productos que no son cupos de destacados del equipo. */
    private const EXTRA = [
        'avisos' => ['portal' => null, 'label' => 'Anuncios publicados', 'cycle' => 'simultaneous'],
        'finca_raiz_etiquetas' => ['portal' => 'fincaraiz', 'label' => 'Etiquetas', 'cycle' => 'month'],
        'proppit_destacadas' => ['portal' => 'proppit', 'label' => 'Destacadas', 'cycle' => 'simultaneous'],
    ];

    public function ready(): bool
    {
        return Schema::hasTable('portal_contracts');
    }

    /** @return array<string, array{portal: ?string, label: string, cycle: string}> portal null: sirve para todos. */
    public static function products(): array
    {
        $products = self::EXTRA;
        foreach (WordPressHighlightService::MARKETS as $key => $market) {
            $parts = explode(' · ', $market['label'], 2);
            $products[$key] = [
                'portal' => match (true) {
                    str_starts_with($key, 'finca_raiz') => 'fincaraiz',
                    str_starts_with($key, 'ciencuadras') => 'ciencuadras',
                    str_starts_with($key, 'proppit') => 'proppit',
                    default => 'mercadolibre',
                },
                'label' => $parts[1] ?? 'Destacado',
                // Ciencuadras da una sola cantidad para toda la vigencia; el reparto por mes es nuestro.
                'cycle' => match (true) {
                    HighlightPeriod::start($key, now()->timestamp) === null => 'simultaneous',
                    str_starts_with($key, 'ciencuadras') => 'contract',
                    default => 'month',
                },
            ];
        }

        return $products;
    }

    public function list(): array
    {
        return DB::table('portal_contracts')->whereNull('archived_at')->orderBy('portal')->orderByDesc('starts_on')->orderByDesc('id')->get()
            ->map(fn (stdClass $row): array => $this->present($row))->all();
    }

    public function save(array $data, string $user, ?int $id = null): array
    {
        $previous = $id === null ? null : DB::table('portal_contracts')->where('id', $id)->whereNull('archived_at')->first();
        abort_if($id !== null && $previous === null, 404, 'El contrato no existe o ya se quitó.');
        $before = collect($previous ? json_decode($previous->items, true) : [])->keyBy('product');
        $products = self::products();
        $items = [];
        foreach ($data['items'] as $item) {
            $product = $products[$item['product']] ?? null;
            if ($product === null || ($product['portal'] !== null && $product['portal'] !== $data['portal'])) {
                throw ValidationException::withMessages(['items' => 'Uno de los productos no es de ese portal.']);
            }
            if (isset($items[$item['product']])) {
                throw ValidationException::withMessages(['items' => 'El producto «'.$product['label'].'» está repetido.']);
            }
            $old = $before->get($item['product']);
            $used = $item['used'] ?? null;
            // La cifra vista en el portal vale desde que se escribió: guardar otra cosa no la rejuvenece.
            $same = $old && $used !== null && (int) ($old['used'] ?? -1) === (int) $used && ! empty($old['used_at']);
            $items[$item['product']] = [
                'product' => $item['product'], 'quantity' => (int) $item['quantity'], 'cycle' => $item['cycle'],
                'used' => $used === null ? null : (int) $used,
                'used_at' => $used === null ? null : ($same ? $old['used_at'] : now()->toIso8601String()),
            ];
        }
        $values = [
            'portal' => $data['portal'], 'name' => $data['name'], 'account' => $data['account'] ?? null,
            'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null,
            'cost' => $data['cost'] ?? null, 'billing' => $data['billing'], 'evidence' => $data['evidence'] ?? null, 'notes' => $data['notes'] ?? null,
            'items' => json_encode(array_values($items), JSON_UNESCAPED_UNICODE), 'updated_by' => mb_substr($user, 0, 150), 'updated_at' => now(),
        ];
        if ($id === null) {
            $id = DB::table('portal_contracts')->insertGetId($values + ['created_at' => now()]);
        } else {
            DB::table('portal_contracts')->where('id', $id)->update($values);
        }
        $this->refresh($id);

        return $this->present(DB::table('portal_contracts')->find($id));
    }

    /** No se borra: deja de mostrarse y de compararse. */
    public function archive(int $id, string $user): bool
    {
        return DB::table('portal_contracts')->where('id', $id)->whereNull('archived_at')
            ->update(['archived_at' => now(), 'updated_by' => mb_substr($user, 0, 150), 'updated_at' => now()]) > 0;
    }

    /** Vuelve a calcular lo usado y lo guarda, para que Reportes lo lea sin repetir las reglas. */
    public function refresh(?int $id = null): int
    {
        $rows = DB::table('portal_contracts')->whereNull('archived_at')->when($id, fn ($query) => $query->where('id', $id))->get();
        foreach ($rows as $row) {
            $usage = $this->usage($row);
            DB::table('portal_contracts')->where('id', $row->id)->update(['usage' => json_encode($usage, JSON_UNESCAPED_UNICODE), 'usage_at' => now()]);
            $this->remember($row, $usage);
        }

        return $rows->count();
    }

    /**
     * Guarda la foto de hoy de cada producto. Cada hora se corrige la del día; las de los días anteriores no se tocan, así que un
     * cambio en el contrato no reescribe lo que ya pasó. Fuera de la vigencia no se guarda nada.
     */
    protected function remember(stdClass $row, array $usage): void
    {
        $today = Carbon::now(self::TIMEZONE)->toDateString();
        if (! Schema::hasTable('portal_quota_days') || ($row->starts_on && substr($row->starts_on, 0, 10) > $today) || ($row->ends_on && substr($row->ends_on, 0, 10) < $today)) {
            return;
        }
        $kept = [];
        foreach ($usage as $item) {
            [$rejected, $pending] = $this->waiting($item['product'], $row->portal);
            DB::table('portal_quota_days')->upsert([[
                'day' => $today, 'contract_id' => $row->id, 'portal' => $row->portal, 'product' => $item['product'], 'label' => mb_substr($item['label'], 0, 120), 'cycle' => $item['cycle'],
                'quantity' => $item['quantity'], 'used' => $item['used'], 'rejected' => $rejected, 'pending' => $pending, 'source' => $item['source'],
                'as_of' => $item['as_of'] ? Carbon::parse($item['as_of'])->utc()->toDateTimeString() : null, 'created_at' => now(), 'updated_at' => now(),
            ]], ['day', 'contract_id', 'product'], ['label', 'cycle', 'quantity', 'used', 'rejected', 'pending', 'source', 'as_of', 'updated_at']);
            $kept[] = $item['product'];
        }
        // Un producto que se quitó hoy del contrato no deja su foto de hoy.
        DB::table('portal_quota_days')->where(['day' => $today, 'contract_id' => $row->id])->whereNotIn('product', $kept)->delete();
    }

    /** @return array{0: ?int, 1: ?int} rechazados y en espera de un producto; null si no se registran */
    private function waiting(string $product, string $portal): array
    {
        if ($product === 'avisos') {
            if (! Schema::hasTable('property_sync_statuses') || ! Schema::hasTable('integrations')) {
                return [null, null];
            }
            $counts = DB::table('property_sync_statuses as s')->join('integrations as i', 'i.id', '=', 's.integration_id')->where(['i.slug' => $portal, 's.environment' => 'production'])
                ->whereIn('s.sync_status', ['error', 'pending', 'syncing'])->selectRaw('s.sync_status, COUNT(*) as total')->groupBy('s.sync_status')->pluck('total', 'sync_status');

            return [(int) ($counts['error'] ?? 0), (int) ($counts['pending'] ?? 0) + (int) ($counts['syncing'] ?? 0)];
        }
        if (! isset(WordPressHighlightService::MARKETS[$product])) {
            return [null, null];
        }
        $rejected = null;
        // Solo Finca Raíz responde si acepta o rechaza un destacado.
        if ($portal === 'fincaraiz' && Schema::hasTable('portal_highlight_orders')) {
            $rejected = DB::table('portal_highlight_orders')->where(['market' => $product, 'status' => 'failed'])
                ->where('updated_at', '>=', Carbon::now(self::TIMEZONE)->startOfDay()->utc()->toDateTimeString())->count();
        }

        return [$rejected, DB::connection('wordpress')->table('wp_skc_destacado_solicitudes')->where(['portal' => $product, 'estado' => 'pendiente'])->count()];
    }

    protected function present(stdClass $row): array
    {
        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $end = $row->ends_on ? Carbon::parse($row->ends_on, self::TIMEZONE) : null;
        $days = $end ? (int) $today->diffInDays($end, false) : null;

        return [
            'id' => (int) $row->id, 'portal' => $row->portal, 'portal_name' => PortalResults::PORTALS[$row->portal] ?? $row->portal,
            'name' => $row->name, 'account' => $row->account, 'starts_on' => $row->starts_on, 'ends_on' => $row->ends_on,
            'days_left' => $days,
            'status' => match (true) {
                $row->starts_on && Carbon::parse($row->starts_on, self::TIMEZONE)->gt($today) => 'future',
                $days === null => 'open',
                $days < 0 => 'expired',
                $days <= 30 => 'expiring',
                default => 'active',
            },
            'cost' => $row->cost === null ? null : (int) $row->cost, 'billing' => $row->billing, 'monthly_cost' => self::monthlyCost($row),
            'evidence' => $row->evidence, 'notes' => $row->notes,
            'items' => json_decode($row->items, true), 'usage' => $row->usage ? json_decode($row->usage, true) : [],
            'usage_at' => $row->usage_at ? Carbon::parse($row->usage_at)->toIso8601String() : null,
            'updated_by' => $row->updated_by, 'updated_at' => Carbon::parse($row->updated_at)->toIso8601String(),
        ];
    }

    /** Lo que cuesta al mes: el valor mensual o el total entre los meses de la vigencia. */
    public static function monthlyCost(stdClass $row): ?int
    {
        if ($row->cost === null) {
            return null;
        }
        if ($row->billing === 'month') {
            return (int) $row->cost;
        }
        if (! $row->starts_on || ! $row->ends_on) {
            return null;
        }
        $months = max(1, (int) round(Carbon::parse($row->starts_on)->diffInDays(Carbon::parse($row->ends_on)) / 30.4375));

        return (int) round($row->cost / $months);
    }

    protected function usage(stdClass $row): array
    {
        $products = self::products();
        $reading = Schema::hasTable('portal_catalog_readings') ? DB::table('portal_catalog_readings')->where(['portal' => $row->portal, 'environment' => 'production'])
            ->whereIn('status', ['ok', 'partial'])->latest('id')->first() : null;

        return array_map(function (array $item) use ($row, $products, $reading): array {
            [$start, $end] = $this->window($item, $row);
            [$used, $source, $asOf] = $this->used($item, $row->portal, $reading, $start);
            $quantity = (int) $item['quantity'];
            $projected = null;
            if ($used !== null && $start && $end) {
                $elapsed = (now()->timestamp - $start) / max(1, $end - $start);
                // Muy al principio del periodo el ritmo no dice nada.
                $projected = $elapsed >= 0.15 && $elapsed <= 1 ? max(0, $quantity - (int) round($used / $elapsed)) : null;
            }

            return [
                'product' => $item['product'], 'label' => $products[$item['product']]['label'] ?? $item['product'], 'cycle' => $item['cycle'],
                'quantity' => $quantity, 'used' => $used, 'remaining' => $used === null ? null : max(0, $quantity - $used),
                'percent' => $used === null || $quantity === 0 ? null : round($used * 100 / $quantity, 1),
                'over' => $used === null ? null : max(0, $used - $quantity),
                'source' => $source, 'as_of' => $asOf, 'renews_on' => $item['cycle'] === 'month' && $end ? Carbon::createFromTimestamp($end, self::TIMEZONE)->toDateString() : null,
                'unused_projection' => $projected,
            ];
        }, json_decode($row->items, true) ?: []);
    }

    /** @return array{0: ?int, 1: ?int} inicio y fin del periodo en que se gasta el cupo */
    private function window(array $item, stdClass $row): array
    {
        if ($item['cycle'] === 'simultaneous') {
            return [null, null];
        }
        if ($item['cycle'] === 'contract') {
            return [$row->starts_on ? Carbon::parse($row->starts_on, self::TIMEZONE)->timestamp : null,
                $row->ends_on ? Carbon::parse($row->ends_on, self::TIMEZONE)->addDay()->timestamp : null];
        }
        $month = Carbon::now(self::TIMEZONE)->startOfMonth();
        // Las etiquetas se renuevan con los destacados de Finca Raíz.
        $market = $item['product'] === 'finca_raiz_etiquetas' ? 'finca_raiz_gold' : $item['product'];

        return [HighlightPeriod::start($market, now()->timestamp) ?? $month->timestamp,
            HighlightPeriod::renewal($market, now()->timestamp) ?? $month->copy()->addMonth()->timestamp];
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string} usado, de dónde sale (reading, seen o registered) y a qué hora */
    private function used(array $item, string $portal, ?stdClass $reading, ?int $start): array
    {
        $product = $item['product'];
        $readAt = $reading?->finished_at ? Carbon::parse($reading->finished_at) : null;
        $quota = $reading?->quota ? json_decode($reading->quota, true) : [];
        $seenAt = ! empty($item['used_at']) ? Carbon::parse($item['used_at']) : null;
        $market = WordPressHighlightService::MARKETS[$product] ?? null;

        if ($product === 'avisos' && $reading) {
            return [(int) ($quota['used'] ?? $reading->listings), 'reading', $readAt?->toIso8601String()];
        }
        if ($product === 'proppit_destacadas' && $reading) {
            return [DB::table('portal_catalog_listings')->where(['portal' => 'proppit', 'environment' => 'production', 'active' => true, 'boosted' => true])->count(), 'reading', $readAt?->toIso8601String()];
        }
        $free = $this->remaining($product, $quota['products'] ?? []);
        if ($product === 'finca_raiz_etiquetas' && $free !== null && $readAt && $readAt->timestamp >= $start) {
            return [max(0, (int) $item['quantity'] - $free), 'reading', $readAt->toIso8601String()];
        }
        if ($product === 'finca_raiz_etiquetas' && $seenAt && $seenAt->timestamp >= $start) {
            $later = Schema::hasTable('portal_tag_orders') ? DB::table('portal_tag_orders')->where('status', 'confirmed')->where('sent_at', '>', $seenAt->copy()->utc()->toDateTimeString())->count() : 0;

            return [(int) $item['used'] + $later, 'seen', $seenAt->toIso8601String()];
        }
        if ($market === null) {
            return [$item['used'] ?? null, isset($item['used']) ? 'seen' : null, $seenAt?->toIso8601String()];
        }
        if ($item['cycle'] === 'simultaneous') {
            $active = DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('estado', 'Publico')->where($market['property_column'], 'Si')->distinct()->count('codigo');
            // Lo liberado aquí que falta quitar allá sigue ocupando el cupo.
            $active += app(WordPressHighlightService::class)->toRemove($product)->count();

            return [$active, 'registered', now()->toIso8601String()];
        }
        if ($start === null) {
            return [$item['used'] ?? null, isset($item['used']) ? 'seen' : null, $seenAt?->toIso8601String()];
        }
        // Finca Raíz informa lo que queda libre de cada producto.
        if ($free !== null && $readAt && $readAt->timestamp >= $start) {
            return [max(0, (int) $item['quantity'] - $free) + $this->registered($market, $readAt->timestamp), 'reading', $readAt->toIso8601String()];
        }
        if ($seenAt && $seenAt->timestamp >= $start) {
            return [(int) $item['used'] + $this->registered($market, $seenAt->timestamp), 'seen', $seenAt->toIso8601String()];
        }

        return [$this->registered($market, $start), 'registered', now()->toIso8601String()];
    }

    private function registered(array $market, int $since): int
    {
        return DB::connection('wordpress')->table('wp_jet_cct_inmuebles_destacados')->where($market['history_column'], 'Si')->where('fecha', '>', $since)->count();
    }

    private function remaining(string $product, array $products): ?int
    {
        if ($product === 'finca_raiz_etiquetas') {
            // Cada etiqueta informa el mismo cupo compartido: no se suman.
            return collect($products)->where('type', 'CUSTOM_TAG')->max('remaining');
        }
        $identifier = ['finca_raiz_silver' => '_DESTACADO_SILVER_', 'finca_raiz_gold' => '_DESTACADO_GOLD_', 'finca_raiz_black' => '_DESTACADO_BLACK_'][$product] ?? null;
        $rows = collect($products)->where('identifier', $identifier);
        if ($rows->isEmpty() && $product === 'finca_raiz_silver') {
            $rows = collect($products)->where('type', 'TURBO'); // «Asciende tu anuncio», ver docs/DESTACADOS.md.
        }

        return $identifier === null || $rows->whereNotNull('remaining')->isEmpty() ? null : (int) $rows->sum('remaining');
    }
}
