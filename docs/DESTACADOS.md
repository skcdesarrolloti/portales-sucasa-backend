# Destacados automáticos en Finca Raíz

`portals:highlights` toma las solicitudes pendientes de `wp_skc_destacado_solicitudes` (`finca_raiz_silver`, `finca_raiz_gold`,
`finca_raiz_black`), activa el producto en Finca Raíz y cierra la solicitud. Corre cada 10 minutos y viene **apagado**, porque
gasta cupo contratado.

## Encenderlo en el servidor

1. `php artisan migrate --force --path=database/migrations/2026_12_21_000002_create_portal_highlight_orders_table.php`
2. `php artisan portals:highlights --dry-run`: muestra los cupos reales del contrato y qué haría. No envía ni gasta nada.
3. `php artisan portals:highlights --force --code=CODIGO`: prueba con un solo inmueble. **Gasta un cupo.** Se repite a los minutos para confirmar.
4. En `.env`: `FINCARAIZ_HIGHLIGHTS_AUTO=true`, y luego `php artisan optimize`.

| Variable | Por defecto | Para qué |
|---|---|---|
| `FINCARAIZ_HIGHLIGHTS_AUTO` | `false` | Enciende la tarea |
| `FINCARAIZ_HIGHLIGHTS_LIMIT` | `10` | Máximo por corrida |
| `FINCARAIZ_SILVER_AS_TURBO` | `true` | El «Silver» interno es «Asciende tu anuncio»: el contrato no trae Silver y los dos tienen 56 cupos |

## Reglas

- Solo inmuebles públicos, publicados y activos en Finca Raíz, con cupo en el contrato y cupo interno de quien lo pidió.
- La solicitud pasa a `destacado` cuando el anuncio muestra el producto (`assigned_products`), no al enviarlo.
- Un rechazo claro se reintenta al día siguiente, hasta 3 veces. Si no se sabe si el portal lo aplicó, a las 6 horas queda en
  `review` y no se reenvía: hay que mirarlo en la oficina virtual.
- Si el anuncio ya tiene otro destacado, no se cambia.
- Cada envío queda en `portal_highlight_orders`.

## Lo que la API no permite

- Finca Raíz (contrato 1.0.0) no documenta cómo **quitar** un producto. Liberar el cupo en el dashboard no lo retira del portal.
- Ciencuadras no ofrece destacados por API. Proppit solo los que ya envía `isBoosted`.

## Cuánto duran y cuándo se renuevan (visto en la oficina virtual el 22-dic-2026)

| Interno | En Finca Raíz | Cupos al mes | Límite interno | Dura |
|---|---|---|---|---|
| Silver | Asciende tu anuncio | 56 | 56 | 24 horas |
| Gold | Gold | 28 | 27 | 30 días |
| Black | Black | 28 | 25 | 30 días |

- Los cupos se renuevan el 29 de cada mes y los que no se usaron se pierden.
- El dashboard comercial **no vence** los destacados: la marca sigue en «Si» y ocupa el cupo de quien lo pidió hasta que alguien la libera.
