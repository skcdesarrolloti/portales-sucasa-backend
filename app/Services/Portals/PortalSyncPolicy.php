<?php

namespace App\Services\Portals;

use App\Models\PropertySyncStatus;
use Carbon\Carbon;
use Throwable;

class PortalSyncPolicy
{
    public static function modifiedAt(object $row): ?Carbon
    {
        $dates = [];
        foreach ([$row->fecha_actualizacion ?? null, $row->cct_modified ?? null] as $value) {
            if (! $value) {
                continue;
            }
            try {
                if (is_numeric($value)) {
                    $dates[] = Carbon::createFromTimestamp((int) $value);
                    continue;
                }
                // WordPress escribe estas fechas en hora de Colombia. Una que quede en el futuro la escribió este panel, en UTC.
                $date = Carbon::parse($value, 'America/Bogota')->utc();
                $dates[] = $date->isFuture() ? Carbon::parse($value, 'UTC') : $date;
            } catch (Throwable) {
                // A malformed source date must not hide the other valid date.
            }
        }

        return collect($dates)->sortByDesc(fn (Carbon $date) => $date->getTimestamp())->first();
    }

    public static function retryError(object $row, PropertySyncStatus $sync): bool
    {
        $attempt = $sync->last_attempt_at;
        if (! $attempt) {
            return false;
        }
        $error = strtolower((string) $sync->last_error);
        // Identity ambiguity requires review, never an automatic new publication.
        if (str_contains($error, 'remote_identity_unknown') || str_contains($error, 'referencias ambiguas')) {
            return false;
        }
        $modified = self::modifiedAt($row);
        if ($modified && $modified->gt($attempt)) {
            return $attempt->lte(now()->subMinutes(5));
        }
        $transient = collect(['timeout', 'timed out', '429', '500', '502', '503', '504',
            'no quota', 'no_quota', 'task_expired', 'sellandrentnotsupported', 'property is deleted', 'listing_deleted',
            'portal_missing', 'portal_hidden', 'ad not found', 'listing not found', 'not processed yet',
            // Ciencuadras: no pudo descargar las fotos, o se actualizó con un código que no era el del anuncio.
            'no se pudieron cargar las fotos', 'desea actualizar no existe',
            // Fincaraíz: se activó antes de que procesara las fotos, o falló por dentro. Al reintentar se reenvía todo.
            'listing has no photos', 'error sending data to fincaraiz', 'duplicate entry'])
            ->contains(fn ($text) => str_contains($error, $text));
        // Los datos incompletos se revisan aquí mismo, sin llamar al portal: basta con volver a mirarlos una vez al día.
        if (data_get($sync->last_response, 'validation_errors')) {
            return $attempt->lte(now()->subDay());
        }
        $minutes = min(1440, 30 * (2 ** min(6, max(0, (int) $sync->attempts - 1))));

        return $transient && $attempt->lte(now()->subMinutes($minutes));
    }
}
