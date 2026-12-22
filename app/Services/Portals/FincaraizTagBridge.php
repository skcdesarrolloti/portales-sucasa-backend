<?php

namespace App\Services\Portals;

use App\Models\PortalTagOrder;
use App\Services\HighlightPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Pone en Fincaraíz las etiquetas «Oportunidad» y «Negociable» de los inmuebles que ya las tienen marcadas en su ficha.
 *
 * El plan da una cantidad de etiquetas al mes, así que:
 *  - un anuncio lleva una sola, y no se vuelve a pedir en el mismo mes del plan;
 *  - si ya tiene alguna, aunque la hayan puesto en su web, no se toca;
 *  - la primera vez se envía una sola: las demás salen cuando esa se ve en el portal.
 * La API no documenta cómo quitar una etiqueta: cambiar la ficha no la retira del portal.
 */
class FincaraizTagBridge extends FincaraizHighlightBridge
{
    public const TYPE = 'CUSTOM_TAG';

    /** Columna de la ficha => [identificador, nombre]. Si tiene las dos, manda la primera. */
    public const TAGS = ['oportunidad' => ['1', 'Oportunidad'], 'negociable' => ['3', 'Negociable']];

    /** Anuncios que se consultan por corrida, para no cargar la API del portal. */
    private const MAX_CALLS = 40;

    /** Mes del plan: el día en que se renovaron los cupos. */
    public static function period(): string
    {
        return HighlightPeriod::renewal('finca_raiz_gold', now()->timestamp) === null ? now()->format('Y-m-01')
            : Carbon::createFromTimestamp((int) HighlightPeriod::start('finca_raiz_gold', now()->timestamp), 'America/Bogota')->toDateString();
    }

    public function run(array $settings, int $limit, bool $dryRun, array $codes, callable $report): array
    {
        $summary = ['confirmed' => 0, 'sent' => 0, 'waiting' => 0, 'review' => 0, 'skipped' => 0, 'failed' => 0];
        $note = function (string $code, string $result, string $detail) use (&$summary, $report): void {
            $summary[$result]++;
            $report($code, $result, $detail);
        };
        // Primero las ya enviadas: al acabarse el cupo Fincaraíz deja de listar el producto, y las últimas quedaban sin confirmar.
        if (! $dryRun) {
            PortalTagOrder::query()->whereIn('status', ['sending', 'sent'])->oldest('updated_at')->limit(self::MAX_CALLS)->get()
                ->each(fn (PortalTagOrder $order) => $note($order->code, ...$this->checkTag($order, $settings)));
        }

        $products = $this->products($settings)->where('type', self::TYPE)->values();
        if ($products->isEmpty()) {
            $report('Etiquetas', 'skipped', 'Sin cupo: se acabó el del mes o el contrato no las incluye.');

            return $summary;
        }

        // Prueba: hasta ver una puesta de verdad, solo va una y no se envía otra mientras no se confirme.
        if (! $dryRun && ! PortalTagOrder::query()->where('status', 'confirmed')->whereNotNull('sent_at')->exists()) {
            if (PortalTagOrder::query()->whereIn('status', ['sending', 'sent', 'review'])->exists() || PortalTagOrder::query()->where('status', 'failed')->count() >= 3) {
                $report('Etiquetas', 'waiting', 'No se envían más hasta que el portal muestre la primera.');

                return $summary;
            }
            $limit = 1;
        }

        $free = (int) $products->max('remaining');
        $period = self::period();
        $orders = $dryRun && ! \Illuminate\Support\Facades\Schema::hasTable('portal_tag_orders') ? collect()
            : PortalTagOrder::query()->where('period', $period)->get()->keyBy('code');
        [$sent, $calls] = [0, 0];
        foreach ($this->candidates($codes) as $row) {
            if ($sent >= $limit || $calls >= self::MAX_CALLS) {
                break;
            }
            if ($free < 1) {
                $report('Etiquetas', 'skipped', 'Sin cupo este mes en Fincaraíz.');
                break;
            }
            $order = $orders->get($row->codigo);
            if ($order && ! ($order->status === 'failed' && $order->attempts < 3 && $order->updated_at->lte(now()->subDay()))) {
                continue; // Ya se puso, está en curso o falló hace poco.
            }
            $sync = $this->sync($row->codigo);
            if ($sync?->sync_status !== 'synced' || ! $sync->external_id) {
                continue;
            }
            $calls++;
            [$result, $detail] = $this->submitTag($row, (string) $sync->external_id, $products, $period, $order, $settings, $dryRun);
            $sent += in_array($result, ['sent', 'waiting', 'failed'], true) ? 1 : 0;
            $free -= in_array($result, ['sent', 'waiting'], true) ? 1 : 0;
            $note($row->codigo, $result, $detail);
        }

        return $summary;
    }

    /** Públicos con oportunidad o negociable en la ficha: primero los destacados en Fincaraíz y los de cambio más reciente. */
    protected function candidates(array $codes): Collection
    {
        $yes = fn (stdClass $row, string $column): bool => in_array(mb_strtolower(trim((string) ($row->{$column} ?? ''))), ['si', 'sí'], true);

        return DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('estado', 'Publico')
            ->where(fn ($query) => $query->whereIn('oportunidad', ['Si', 'Sí'])->orWhereIn('negociable', ['Si', 'Sí']))
            ->when($codes, fn ($query) => $query->whereIn('codigo', $codes))
            ->get(['codigo', 'oportunidad', 'negociable', 'finca_raiz_gold', 'finca_raiz_black', 'fecha_actualizacion'])
            ->unique('codigo')
            ->map(function (stdClass $row) use ($yes): stdClass {
                $row->codigo = trim((string) $row->codigo);
                $row->tag = $yes($row, 'oportunidad') ? 'oportunidad' : 'negociable';
                $row->order = [$yes($row, 'finca_raiz_black') || $yes($row, 'finca_raiz_gold') ? 0 : 1, $row->tag === 'oportunidad' ? 0 : 1, -(int) $row->fecha_actualizacion];

                return $row;
            })
            ->filter(fn (stdClass $row): bool => $row->codigo !== '')
            ->sortBy('order')->values();
    }

    /** @return array{0: string, 1: string} */
    protected function submitTag(stdClass $row, string $listingId, Collection $products, string $period, ?PortalTagOrder $order, array $settings, bool $dryRun): array
    {
        [$identifier, $name] = self::TAGS[$row->tag];
        if (! $products->contains('identifier', $identifier)) {
            return ['skipped', "El contrato no incluye la etiqueta {$name}."];
        }
        $listing = $this->listingRow($this->client->getListing((string) $settings['api_key'], $listingId, (string) $settings['client_id']));
        if ($listing === null) {
            return ['skipped', 'Fincaraíz no entregó el anuncio; se reintenta en la próxima corrida.'];
        }
        if ((int) ($listing['status'] ?? 0) !== 4) {
            return ['skipped', 'El anuncio no está activo en Fincaraíz.'];
        }
        $key = ['code' => $row->codigo, 'period' => $period];
        if ($this->tagOf($listing) !== null) {
            if (! $dryRun) {
                PortalTagOrder::updateOrCreate($key, ['tag' => $this->tagOf($listing), 'listing_id' => $listingId, 'status' => 'confirmed', 'confirmed_at' => now(), 'message' => 'Ya la tenía en el portal.']);
            }

            return ['confirmed', 'Ya tiene una etiqueta en el portal.'];
        }
        $mapped = $this->mapper->map($row->codigo, $settings);
        if ($mapped['errors'] !== []) {
            return ['skipped', implode(' ', $mapped['errors'])];
        }
        if ($dryRun) {
            return ['sent', "Se pondría «{$name}»."];
        }

        // Se registra antes de enviar: si el proceso se corta aquí, no se gasta el cupo dos veces.
        $order = PortalTagOrder::updateOrCreate($key, ['tag' => $identifier, 'listing_id' => $listingId, 'status' => 'sending', 'task_id' => null, 'message' => null,
            'attempts' => ($order?->attempts ?? 0) + 1, 'sent_at' => now()]);
        $result = $this->client->updateListing($listingId, $mapped['payload'] + ['products' => [['type' => self::TYPE, 'identifier' => $identifier]]], (string) $settings['api_key']);
        if (! ($result['ok'] ?? false)) {
            // Un 4xx es un rechazo claro; con un corte o un 5xx no se sabe si el portal alcanzó a aplicarla.
            $rejected = (int) ($result['status'] ?? 0) >= 400 && (int) ($result['status'] ?? 0) < 500;
            $order->update(['status' => $rejected ? 'failed' : 'sent', 'message' => $this->error($result['data'] ?? [])]);

            return [$rejected ? 'failed' : 'waiting', (string) $order->message];
        }
        $taskId = data_get($result, 'data.task.id');
        $order->update(['status' => 'sent', 'task_id' => is_string($taskId) ? $taskId : null]);

        return ['sent', "«{$name}» enviada."];
    }

    /** @return array{0: string, 1: string} */
    protected function checkTag(PortalTagOrder $order, array $settings): array
    {
        $listing = $this->listingRow($this->client->getListing((string) $settings['api_key'], (string) $order->listing_id, (string) $settings['client_id']));
        if ($listing !== null && $this->tagOf($listing) === $order->tag) {
            $order->update(['status' => 'confirmed', 'confirmed_at' => now(), 'message' => null]);

            return ['confirmed', 'Etiqueta visible en Fincaraíz.'];
        }
        $task = $order->task_id ? $this->client->getTask($order->task_id, (string) $settings['api_key']) : null;
        $states = [strtoupper((string) data_get($task, 'data.task.status')), strtoupper((string) data_get($task, 'data.task.content.0.status'))];
        if (($task['ok'] ?? false) && in_array('ERROR', $states, true)) {
            $order->update(['status' => 'failed', 'message' => $this->error($task['data'])]);

            return ['failed', (string) $order->message];
        }
        if ($order->sent_at?->lte(now()->subHours(6))) {
            $order->update(['status' => 'review', 'message' => 'Fincaraíz no confirmó la etiqueta en 6 horas. Revísala en la oficina virtual.']);

            return ['review', (string) $order->message];
        }
        $order->touch();

        return ['waiting', 'Fincaraíz aún no muestra la etiqueta.'];
    }

    /** Identificador de la etiqueta que muestra el anuncio, o null. El número solo cuenta si el producto es una etiqueta. */
    protected function tagOf(array $listing): ?string
    {
        $tag = collect($listing['assigned_products'] ?? [])->first(fn ($item) => is_array($item) && strtoupper((string) ($item['type'] ?? '')) === self::TYPE);

        return $tag === null ? null : (string) ($tag['identifier'] ?? '');
    }
}
