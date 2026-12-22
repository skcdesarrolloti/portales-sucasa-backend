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
| `FINCARAIZ_SILVER_AS_TURBO` | `true` | La columna `finca_raiz_silver` guarda «Asciende tu anuncio»: el contrato no trae «Destacado Silver», que es otro producto |

## Reglas

- Solo inmuebles públicos, publicados y activos en Finca Raíz, con cupo en el contrato y cupo interno de quien lo pidió.
- La solicitud pasa a `destacado` cuando el anuncio muestra el producto (`assigned_products`), no al enviarlo.
- Un rechazo claro se reintenta al día siguiente, hasta 3 veces. Si no se sabe si el portal lo aplicó, a las 6 horas queda en
  `review` y no se reenvía: hay que mirarlo en la oficina virtual.
- Si el anuncio ya tiene otro destacado, no se cambia.
- Cada envío queda en `portal_highlight_orders`.

## Etiquetas de Finca Raíz

`portals:tags` pone por la API (`CUSTOM_TAG`) las etiquetas del plan, 35 al mes, en los inmuebles públicos que ya las tienen en su ficha:
«Oportunidad» (`1`) si `oportunidad` es Si y, si no, «Negociable» (`3`). Corre cada 30 minutos junto con los destacados automáticos.

- Primero van los que tienen Gold o Black, luego las oportunidades y, entre ellos, los de cambio más reciente.
- Un anuncio lleva una sola. Si ya tiene alguna no se toca, y no se repite en el mismo mes del plan (`portal_tag_orders`).
- La primera vez se envía una sola y no sale otra hasta que el portal la muestre.
- La API no documenta cómo quitar una etiqueta: cambiar la ficha no la retira.
- «Bajó de precio» y «Remodelado» no se usan: la ficha no guarda ese dato de forma confiable.

1. `php artisan migrate --force --path=database/migrations/2026_12_22_000002_create_portal_tag_orders_table.php`
2. `php artisan portals:tags --dry-run`: muestra el cupo y a quién se le pondría. No envía ni gasta nada.
3. Se apagan solas con `FINCARAIZ_TAGS_AUTO=false`; `FINCARAIZ_TAGS_LIMIT` es el máximo por corrida (10).

## Lo que la API no permite

- Finca Raíz (contrato 1.0.0) no documenta cómo **quitar** un producto. Liberar el cupo en el dashboard no lo retira del portal.
- Ciencuadras no ofrece destacados por API: se activan en su web y se marcan en Por activar.
- Proppit no deja activar un superdestacado por API (`isBoosted` solo es el destacado normal), pero sí informa cuáles lo están.

## Proppit: cerrar solo lo que ya se activó

`proppit:sync-highlights` consulta la API de Proppit para CRM (`crms.proppit.com`, solo lectura) y compara con lo nuestro:

- cierra las solicitudes de los que ya están superdestacados;
- libera el cupo de los marcados que allá ya no lo están (con un día de espera para los recién marcados);
- dice cuántos están superdestacados sin registrar aquí.

Si no logra leer la lista completa, no cambia nada. Corre cada hora cuando `PROPPIT_HIGHLIGHTS_SYNC=true`; viene **apagado**.

1. `php artisan proppit:sync-highlights --dry-run`: usa las mismas credenciales de publicar.
2. Si Proppit no las acepta, se piden a crms@lifullconnect.com y van en `PROPPIT_CRMS_CLIENT_ID` y `PROPPIT_CRMS_CLIENT_SECRET`.
3. Con la prueba bien: `PROPPIT_HIGHLIGHTS_SYNC=true` en `.env` y `php artisan optimize`.

## Qué queda automático

| Paso | Finca Raíz | Proppit | Ciencuadras |
|---|---|---|---|
| Elegir y pedir (agente del dashboard) | Sí | Sí | Sí |
| Activar en el portal | Sí (`portals:highlights`) | A mano en su web | A mano en su web |
| Cerrar la solicitud | Sí | Sí (`proppit:sync-highlights`) | A mano, en Por activar |
| Quitar la marca al terminar | Sí | Sí, cuando deja de estar | Sí, por fecha |

## Cupos y duración de cada portal (visto en las cuentas el 22-dic-2026)

Las reglas están en `app/Services/HighlightPeriod.php` y, iguales, en el dashboard comercial (`CommercialHighlightPeriod`).
Si cambia un plan, se cambian en los dos.

| Cupo (como se llama en el portal) | Columna en la base | Contratado | Se renueva | Dura |
|---|---|---|---|---|
| Finca Raíz · Asciende tu anuncio | `finca_raiz_silver` | 56 al mes | El 29 | 24 horas |
| Finca Raíz · Destacado Gold | `finca_raiz_gold` | 28 al mes | El 29 | 30 días |
| Finca Raíz · Destacado Black | `finca_raiz_black` | 28 al mes | El 29 | 30 días |
| Ciencuadras · Ascendido | `ciencuadras_ascendidos` | 180 por 3 meses (60 al mes) | El 4 | 1 día |
| Ciencuadras · Destacado | `ciencuadras_destacados` | 180 por 3 meses (60 al mes) | El 4 | 1 mes |
| Proppit · Superdestacado | `proppit_promocionados` | 200 a la vez | No aplica | No vence |

- **Finca Raíz y Ciencuadras:** cada activación gasta un cupo del mes, aunque el destacado termine o se quite antes. «Usados» son las
  activaciones registradas desde la última renovación. En Finca Raíz lo que no se usa se pierde. En Ciencuadras el reparto por mes es
  nuestro: el portal da los 180 de una vez.
- **Proppit:** cuentan los que están destacados. Al quitar uno, el cupo queda libre.
- Lo que se activa en el portal sin registrarlo aquí no cuenta como usado. El 22-dic, 80 de los 93 superdestacados de Proppit no estaban registrados.
- `highlights:expire` corre cada hora y quita la marca de los destacados que ya terminaron (`--dry-run` solo los muestra).
