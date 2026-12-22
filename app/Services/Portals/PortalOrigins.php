<?php

namespace App\Services\Portals;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Por qué canal llegó primero cada búsqueda (tarea de arriendo o venta).
 *
 * Junta las llamadas registradas en Comercial con los contactos cargados de los archivos de cada portal (Resultados). No cambia
 * el medio de la tarea ni guarda teléfonos, correos o nombres: compara huellas con clave.
 *
 *  - Cuenta lo ocurrido hasta DAYS días antes de crear la tarea y después de la tarea anterior de esa persona del mismo tema.
 *  - Una tarea abierta con una llamada vieja (de otra búsqueda, a veces de años atrás) queda «pending»: nadie registró por dónde volvió.
 *  - Dos canales el mismo día sin la hora de los dos: «sin confirmar». No se decide por la hora en que alguien lo digitó.
 *  - Mismo correo con otro teléfono: puede ser otra persona. No se une; si cambiaría el resultado, queda «sin confirmar».
 */
class PortalOrigins
{
    public const RULE_VERSION = 1;

    public const DAYS = 60;

    /** Un correo que usan tantos teléfonos no identifica a nadie («no tiene», el de la oficina…). */
    private const SHARED_EMAIL = 3;

    private const TIMEZONE = 'America/Bogota';

    /** Medio de Comercial => portal. Lo demás queda con su nombre. */
    private const CHANNELS = ['finca raíz' => 'fincaraiz', 'finca raiz' => 'fincaraiz', 'fincaraiz' => 'fincaraiz', 'proppit' => 'proppit',
        'cien cuadras' => 'ciencuadras', 'ciencuadras' => 'ciencuadras', 'mercado libre' => 'mercadolibre', 'mercadolibre' => 'mercadolibre'];

    public function __construct(protected PortalResults $results) {}

    public function ready(): bool
    {
        return Schema::hasTable('portal_origins');
    }

    public static function channel(?string $medium): ?string
    {
        $medium = trim((string) $medium);

        return $medium === '' ? null : (self::CHANNELS[mb_strtolower($medium)] ?? mb_substr($medium, 0, 60));
    }

    /** Recalcula las tareas creadas desde $since. @return array<string, int> */
    public function refresh(Carbon $since, bool $dryRun = false): array
    {
        $summary = ['confirmed' => 0, 'ambiguous' => 0, 'pending' => 0, 'other_first' => 0, 'changed' => 0];
        foreach (['Arriendo', 'Venta'] as $topic) {
            $events = $this->events($topic, $since->copy()->subDays(self::DAYS + 1));
            // También las anteriores: la tarea previa de la persona separa una búsqueda de la siguiente.
            $tasks = DB::connection('wordpress')->table('wp_jet_cct_tickets')->where('tema_ayuda', $topic)->where('fecha', '>=', $since->copy()->subDays(self::DAYS + 1)->timestamp)
                ->orderBy('fecha')->orderBy('_ID')->get(['_ID', 'fecha', 'medio', 'id_llamada', 'celular_solicitante', 'celular_wsp', 'correo_solicitante']);
            $previousDay = [];
            $rows = [];
            foreach ($tasks as $task) {
                $day = $this->day((int) $task->fecha);
                [$phone, $email] = $this->hashes($task->celular_solicitante ?: $task->celular_wsp, $task->correo_solicitante);
                $person = $phone ?? $email;
                $after = $person !== null ? ($previousDay[$person] ?? null) : null;
                if ($person !== null) {
                    $previousDay[$person] = $day;
                }
                if ((int) $task->fecha < $since->timestamp) {
                    continue;
                }
                $own = array_merge($phone !== null ? $events['phone'][$phone] ?? [] : [], $phone === null && $email !== null ? $events['email'][$email] ?? [] : []);
                // La llamada que creó la tarea cuenta aunque el teléfono se haya corregido después.
                $origin = $events['call'][(int) $task->id_llamada] ?? null;
                if ($origin !== null && ! in_array($origin, $own, true)) {
                    $own[] = ['day' => min($origin['day'], $day)] + $origin;
                }
                $doubtful = $phone !== null && $email !== null && ! isset($events['shared'][$email])
                    ? array_filter($events['email'][$email] ?? [], fn (array $event): bool => $event['phone'] !== $phone) : [];
                $result = self::resolve($own, $doubtful, $day, self::channel($task->medio), $after);
                $rows[(int) $task->_ID] = $result + ['topic' => $topic, 'ticket_channel' => self::channel($task->medio)];
                $summary[$result['status']]++;
                $summary['other_first'] += $result['status'] === 'confirmed' && $result['first_channel'] !== self::channel($task->medio) ? 1 : 0;
            }
            $summary['changed'] += $dryRun ? 0 : $this->store($rows);
        }

        return $summary;
    }

    /**
     * Regla, sin base de datos. Cada evento: ['channel', 'day' (AAAA-MM-DD), 'time' (HH:MM:SS o null), 'source' (call o lead)].
     *
     * @param  array<int, array>  $own  de la misma persona
     * @param  array<int, array>  $doubtful  con su correo pero otro teléfono
     * @param  ?string  $after  día de su tarea anterior: lo de ese día o antes es de la otra búsqueda
     */
    public static function resolve(array $own, array $doubtful, string $taskDay, ?string $taskChannel, ?string $after = null): array
    {
        $from = Carbon::parse($taskDay)->subDays(self::DAYS)->toDateString();
        $inside = fn (array $event): bool => $event['channel'] !== null && $event['day'] >= $from && $event['day'] <= $taskDay && ($after === null || $event['day'] > $after || $event['day'] === $taskDay);
        $own = array_values(array_filter($own, $inside));
        $doubtful = array_values(array_filter($doubtful, $inside));
        $base = ['first_channel' => $taskChannel, 'first_on' => null, 'first_has_time' => false, 'assisting' => [], 'status' => 'pending', 'reason' => 'no_events',
            'calls' => count(array_filter($own, fn (array $event): bool => $event['source'] === 'call')), 'leads' => count(array_filter($own, fn (array $event): bool => $event['source'] === 'lead'))];
        if ($own === []) {
            return $base;
        }
        usort($own, fn (array $a, array $b): int => [$a['day'], $a['time'] ?? '99'] <=> [$b['day'], $b['time'] ?? '99']);
        $first = $own[0];
        $sameDay = array_filter($own, fn (array $event): bool => $event['day'] === $first['day']);
        $others = array_filter($sameDay, fn (array $event): bool => $event['channel'] !== $first['channel']);
        // El orden dentro del día solo se sabe si todos los del día tienen su hora real y no empatan.
        $tie = $others !== [] && array_filter($sameDay, fn (array $event): bool => $event['time'] === null || ($event['channel'] !== $first['channel'] && $event['time'] === $first['time'])) !== [];
        $doubt = array_filter($doubtful, fn (array $event): bool => $event['channel'] !== $first['channel'] && $event['day'] <= $first['day']) !== [];
        $channels = array_values(array_unique(array_column($own, 'channel')));
        if ($taskChannel !== null && ! in_array($taskChannel, $channels, true)) {
            $channels[] = $taskChannel;
        }

        return [
            'first_channel' => $first['channel'], 'first_on' => $first['day'], 'first_has_time' => $first['time'] !== null,
            'assisting' => array_values(array_diff($channels, [$first['channel']])),
            'status' => $tie || $doubt ? 'ambiguous' : 'confirmed', 'reason' => $tie ? 'same_day' : ($doubt ? 'identity' : null),
        ] + $base;
    }

    /** Guarda lo que cambió y conserva el resultado anterior. */
    protected function store(array $rows): int
    {
        $changed = 0;
        foreach (array_chunk($rows, 500, true) as $chunk) {
            $stored = DB::table('portal_origins')->whereIn('ticket_id', array_keys($chunk))->get()->keyBy('ticket_id');
            foreach ($chunk as $ticket => $row) {
                $old = $stored->get($ticket);
                $values = ['assisting' => json_encode($row['assisting'], JSON_UNESCAPED_UNICODE), 'first_has_time' => (int) $row['first_has_time'], 'rule_version' => self::RULE_VERSION] + $row;
                if (! $old) {
                    DB::table('portal_origins')->insert($values + ['ticket_id' => $ticket, 'created_at' => now(), 'updated_at' => now()]);

                    continue;
                }
                $different = array_filter($values, fn ($value, string $key): bool => (string) $value !== (string) ($key === 'assisting' ? json_encode(json_decode((string) $old->assisting, true) ?? [], JSON_UNESCAPED_UNICODE) : $old->{$key}), ARRAY_FILTER_USE_BOTH);
                if ($different === []) {
                    continue;
                }
                $moved = array_intersect_key($different, array_flip(['first_channel', 'status', 'assisting'])) !== [];
                DB::table('portal_origins')->where('ticket_id', $ticket)->update($values + ['updated_at' => now()] + ($moved ? ['changed_at' => now(), 'previous' => json_encode([
                    'first_channel' => $old->first_channel, 'first_on' => $old->first_on, 'assisting' => json_decode((string) $old->assisting, true), 'status' => $old->status,
                    'rule_version' => (int) $old->rule_version, 'until' => now()->toIso8601String(),
                ], JSON_UNESCAPED_UNICODE)] : []));
                $changed += $moved ? 1 : 0;
            }
        }

        return $changed;
    }

    /** @return array{phone: array<string, array>, email: array<string, array>, call: array<int, array>, shared: array<string, bool>} */
    protected function events(string $topic, Carbon $since): array
    {
        $phones = $emails = $owners = $calls = [];
        $add = function (?string $phone, ?string $email, array $event) use (&$phones, &$emails, &$owners): void {
            $event['phone'] = $phone;
            if ($phone !== null) {
                $phones[$phone][] = $event;
            }
            if ($email !== null) {
                $emails[$email][] = $event;
                $owners[$email][$phone ?? 'sin'] = true;
            }
        };
        DB::connection('wordpress')->table('wp_jet_cct_cct_llamadas')->where('tema_ayuda', $topic)->where('fecha', '>=', $since->timestamp)->orderBy('_ID')
            ->get(['_ID', 'fecha', 'medio', 'celular', 'celular_wsp', 'email'])->each(function ($call) use ($add, &$calls): void {
                [$phone, $email] = $this->hashes($call->celular ?: $call->celular_wsp, $call->email);
                $at = Carbon::createFromTimestamp((int) $call->fecha, self::TIMEZONE);
                // A medianoche exacta la llamada solo guardó el día.
                $event = ['id' => (int) $call->_ID, 'channel' => self::channel($call->medio), 'day' => $at->toDateString(), 'time' => $at->format('H:i:s') === '00:00:00' ? null : $at->format('H:i:s'), 'source' => 'call'];
                $add($phone, $email, $event);
                $calls[(int) $call->_ID] = $event + ['phone' => $phone];
            });
        if ($this->results->ready()) {
            // El contacto del portal trae una sola huella: la del teléfono o, si no hay, la del correo. No dice si busca arriendo o venta.
            DB::table('portal_leads')->whereNotNull('contact_hash')->where('occurred_at', '>=', $since->copy()->setTimezone(self::TIMEZONE)->format('Y-m-d 00:00:00'))->orderBy('id')
                ->get(['portal', 'occurred_at', 'contact_hash'])->each(function ($lead) use (&$phones, &$emails): void {
                    $event = ['channel' => $lead->portal, 'day' => substr($lead->occurred_at, 0, 10), 'time' => substr($lead->occurred_at, 11, 8) === '00:00:00' ? null : substr($lead->occurred_at, 11, 8), 'source' => 'lead', 'phone' => null];
                    $phones[$lead->contact_hash][] = ['phone' => $lead->contact_hash] + $event;
                    $emails[$lead->contact_hash][] = $event;
                });
        }

        return ['phone' => $phones, 'email' => $emails, 'call' => $calls, 'shared' => array_filter(array_map(fn (array $list): bool => count($list) >= self::SHARED_EMAIL, $owners))];
    }

    /** @return array{0: ?string, 1: ?string} huella del teléfono y del correo, con la misma clave de los contactos cargados */
    protected function hashes(?string $phone, ?string $email): array
    {
        return [$this->results->contactHash($phone, null), $this->results->contactHash(null, $email)];
    }

    private function day(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, self::TIMEZONE)->toDateString();
    }
}
