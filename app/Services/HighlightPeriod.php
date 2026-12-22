<?php

namespace App\Services;

/**
 * Cómo cobra cada portal sus destacados (visto en las cuentas el 22-dic-2026, docs/DESTACADOS.md). Copia igual en
 * control-servicios-comerciales src/Commercial/CommercialHighlightPeriod.php: mantener ambas iguales.
 *  - Con `renews`, el plan da una cantidad por mes que se renueva ese día. Cada activación gasta un cupo aunque el
 *    destacado termine o se quite antes, y lo que no se usa se pierde.
 *  - Sin `renews`, son cupos a la vez: el destacado sigue hasta que se quita y ahí el cupo vuelve a quedar libre.
 *  - `days`: cuánto dura el destacado en el portal (null = no vence).
 *  - `product`: cómo se llama en el portal, cuando no se llama igual que aquí.
 */
final class HighlightPeriod
{
    private const TIMEZONE = 'America/Bogota';
    /** Ciencuadras vende el plan por 3 meses (180 de cada uno) desde el día 4: aquí se reparte por mes. */
    public const RULES = [
        'finca_raiz_silver' => ['days' => 1, 'renews' => 29, 'product' => 'Asciende tu anuncio'],
        'finca_raiz_gold' => ['days' => 30, 'renews' => 29, 'product' => ''],
        'finca_raiz_black' => ['days' => 30, 'renews' => 29, 'product' => ''],
        'ciencuadras_ascendidos' => ['days' => 1, 'renews' => 4, 'product' => ''],
        'ciencuadras_destacados' => ['days' => 30, 'renews' => 4, 'product' => ''],
        'proppit_promocionados' => ['days' => null, 'renews' => null, 'product' => 'Superdestacado'],
    ];

    /** Días que dura el destacado en el portal; null si no vence. */
    public static function days(string $portal): ?int
    {
        return self::RULES[$portal]['days'] ?? null;
    }

    /** Nombre del producto en el portal, si no es el mismo de aquí. */
    public static function product(string $portal): string
    {
        return self::RULES[$portal]['product'] ?? '';
    }

    /** Cuándo empezó el mes del plan (medianoche de Colombia); null si los cupos son a la vez. */
    public static function start(string $portal, int $now): ?int
    {
        return self::renewalDate($portal, $now, false);
    }

    /** Cuándo se renuevan los cupos; null si son a la vez. */
    public static function renewal(string $portal, int $now): ?int
    {
        return self::renewalDate($portal, $now, true);
    }

    /** Hasta cuándo dura un destacado activado en $since; null si no vence. */
    public static function expiresAt(string $portal, int $since): ?int
    {
        $days = self::days($portal);
        return $days === null ? null : $since + $days * 86400;
    }

    /** «24 horas», «30 días» o vacío si no vence. */
    public static function duration(string $portal): string
    {
        return match (self::days($portal)) {
            null => '',
            1 => '24 horas',
            default => self::days($portal) . ' días',
        };
    }

    /** Cómo funcionan los cupos del portal, para mostrarlo junto a ellos. */
    public static function note(string $portal, int $now): string
    {
        if (!isset(self::RULES[$portal])) {
            return '';
        }
        $product = self::product($portal) !== '' ? 'En el portal es «' . self::product($portal) . '». ' : '';
        $renewal = self::renewal($portal, $now);
        return $product . ($renewal === null
            ? 'No vence: el cupo vuelve al liberarlo.'
            : 'Dura ' . self::duration($portal) . '. Cupos del mes: se renuevan el ' . self::day($renewal) . '.');
    }

    /** Fecha corta de Colombia (d/m/Y). */
    public static function day(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('d/m/Y');
    }

    private static function renewalDate(string $portal, int $now, bool $next): ?int
    {
        $day = self::RULES[$portal]['renews'] ?? null;
        if ($day === null) {
            return null;
        }
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::TIMEZONE));
        // En los meses sin ese día (29 de febrero) se renueva el último.
        $of = static fn(\DateTimeImmutable $month): \DateTimeImmutable => $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($day, (int) $month->format('t')))->setTime(0, 0);
        $first = $today->setDate((int) $today->format('Y'), (int) $today->format('n'), 1);
        $current = $of($first);
        if ($next) {
            return ($today < $current ? $current : $of($first->modify('+1 month')))->getTimestamp();
        }
        return ($today >= $current ? $current : $of($first->modify('-1 month')))->getTimestamp();
    }
}
