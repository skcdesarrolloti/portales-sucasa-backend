<?php

namespace App\Services\Portals;

use App\Models\Property;
use App\Models\PropertySyncStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contactos y visitas por portal. Ningún portal los entrega por API y Finca Raíz y Ciencuadras prohíben leerlos con robots,
 * así que entran por el archivo que cada uno permite descargar. No se guardan nombres, teléfonos ni correos.
 */
class PortalResults
{
    public const PORTALS = ['fincaraiz' => 'Finca Raíz', 'ciencuadras' => 'Ciencuadras', 'proppit' => 'Proppit', 'mercadolibre' => 'Mercado Libre'];

    public function __construct(protected CiencuadrasActiveProperties $ciencuadras) {}

    public function ready(): bool
    {
        return Schema::hasTable('portal_leads') && Schema::hasTable('portal_metrics');
    }

    /** @param array<int, array{date: string, reference?: ?string, channel?: ?string, phone?: ?string, email?: ?string}> $rows */
    public function import(string $portal, array $rows): array
    {
        $codes = Property::query()->pluck('code')->mapWithKeys(fn ($code) => [(string) $code => (string) $code]);
        $syncs = PropertySyncStatus::query()->whereHas('integration', fn ($query) => $query->where('slug', $portal))->with('property:id,code')
            ->get(['id', 'property_id', 'integration_id', 'external_id', 'external_url']);
        $references = [];
        foreach ($syncs as $sync) {
            foreach ([$sync->external_id, preg_match('~(\d{5,})/?$~', (string) $sync->external_url, $match) ? $match[1] : null] as $reference) {
                if ($reference && $sync->property) {
                    $references[(string) $reference] = (string) $sync->property->code;
                }
            }
        }

        $records = [];
        $unlinked = 0;
        foreach ($rows as $row) {
            $reference = trim((string) ($row['reference'] ?? ''));
            $source = $portal === 'ciencuadras' ? $this->ciencuadras->sourceCode($reference) : preg_replace('/^SKC-/i', '', $reference);
            $code = $references[$reference] ?? $codes[$source] ?? null;
            $unlinked += $code === null ? 1 : 0;
            $contact = $this->contactHash($row['phone'] ?? null, $row['email'] ?? null);
            $date = Carbon::parse($row['date'])->format('Y-m-d H:i:s');
            $channel = mb_substr(trim((string) ($row['channel'] ?? '')), 0, 60) ?: null;
            $key = hash('sha256', implode('|', [$portal, $date, $reference, $contact, mb_strtolower((string) $channel)]));
            $records[$key] = ['portal' => $portal, 'lead_key' => $key, 'occurred_at' => $date, 'reference' => $reference ?: null,
                'code' => $code, 'channel' => $channel, 'contact_hash' => $contact, 'created_at' => now(), 'updated_at' => now()];
        }
        $new = 0;
        foreach (array_chunk(array_values($records), 500) as $chunk) {
            $new += DB::table('portal_leads')->insertOrIgnore($chunk);
        }

        return ['received' => count($rows), 'new' => $new, 'repeated' => count($rows) - $new, 'unlinked' => $unlinked];
    }

    public function saveMonth(string $portal, string $month, array $values): void
    {
        DB::table('portal_metrics')->updateOrInsert(['portal' => $portal, 'month' => $month], $values + ['updated_at' => now()]);
    }

    /** Meses en formato AAAA-MM, ambos incluidos. */
    public function summary(string $from, string $to): array
    {
        $start = $from.'-01 00:00:00';
        $end = Carbon::parse($to.'-01')->addMonth()->format('Y-m-d 00:00:00');
        $metrics = DB::table('portal_metrics')->whereBetween('month', [$from, $to])->get()->groupBy('portal');
        $leads = DB::table('portal_leads')->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)
            ->get(['portal', 'code', 'channel', 'contact_hash']);
        $people = $leads->whereNotNull('contact_hash')->groupBy('contact_hash')->map(fn ($rows) => $rows->pluck('portal')->unique()->values());
        // El primer contacto de cada persona, contando también lo anterior al periodo.
        $first = [];
        foreach ($people->keys()->chunk(500) as $chunk) {
            DB::table('portal_leads')->whereIn('contact_hash', $chunk->all())->orderByDesc('occurred_at')->orderByDesc('id')
                ->get(['contact_hash', 'portal', 'occurred_at'])->each(function ($row) use (&$first): void {
                    $first[$row->contact_hash] = $row;
                });
        }

        $portals = collect(self::PORTALS)->map(function (string $name, string $portal) use ($metrics, $leads, $people, $first, $start): array {
            $months = $metrics->get($portal, collect());
            $own = $leads->where('portal', $portal);
            $sum = fn (string $field) => $months->whereNotNull($field)->isEmpty() ? null : (int) $months->sum($field);
            $imported = $own->count();
            $contacts = $sum('contacts') ?? ($imported ?: null);
            $cost = $sum('cost');

            return [
                'portal' => $portal, 'name' => $name,
                'impressions' => $sum('impressions'), 'visits' => $sum('visits'), 'contacts' => $contacts, 'imported' => $imported,
                'people' => $imported ? $own->pluck('contact_hash')->filter()->unique()->count() : null,
                'shared_people' => $imported ? $people->filter(fn ($list) => $list->count() > 1 && $list->contains($portal))->count() : null,
                'first_origin' => $imported ? collect($first)->filter(fn ($row) => $row->portal === $portal && $row->occurred_at >= $start)->count() : null,
                'cost' => $cost, 'cost_per_contact' => $cost !== null && $contacts ? (int) round($cost / $contacts) : null,
                'channels' => $own->countBy(fn ($row) => $row->channel ?: 'Sin dato')->sortDesc()->all(),
                'unlinked' => $own->whereNull('code')->count(),
            ];
        })->values()->all();

        return [
            'from' => $from, 'to' => $to, 'portals' => $portals,
            'people' => $people->count(), 'shared_people' => $people->filter(fn ($list) => $list->count() > 1)->count(),
            'properties' => $leads->whereNotNull('code')->groupBy('code')->map(fn ($rows, $code) => ['code' => (string) $code, 'contacts' => $rows->count(),
                'people' => $rows->pluck('contact_hash')->filter()->unique()->count(), 'portals' => $rows->countBy('portal')->all()])
                ->sortByDesc('contacts')->take(20)->values()->all(),
        ];
    }

    /** Huella con clave del teléfono o, si falta, del correo. También la usa PortalOrigins. */
    public function contactHash(?string $phone, ?string $email): ?string
    {
        $digits = substr((string) preg_replace('/\D+/', '', (string) $phone), -10);
        $email = mb_strtolower(trim((string) $email));
        $value = strlen($digits) >= 7 ? 'tel:'.$digits : (filter_var($email, FILTER_VALIDATE_EMAIL) ? 'mail:'.$email : null);

        return $value === null ? null : hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
