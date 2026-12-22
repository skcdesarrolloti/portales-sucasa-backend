# Cuándo se publica y cuándo se retira un inmueble

Cada 5 minutos se compara el estado del inmueble en WordPress con lo que hay en cada portal. Primero van los retiros, luego los cambios de los funcionarios y al final los reintentos.

| En WordPress | Qué se hace |
|---|---|
| Pasa a «Publico» | Se publica o se reactiva |
| Deja de ser «Publico» | Se retira |
| Se edita estando público | Se actualiza |
| Se borra la ficha | Se retira en Fincaraíz y Proppit. En Ciencuadras queda un aviso: sin ficha no hay datos para pedir el retiro |

Si faltan más de 25 fichas de golpe no se retira nada: es más probable una falla de WordPress.

## Por qué un inmueble público puede no verse

| Mensaje | Qué significa | Qué hacer |
|---|---|---|
| Sin cupos disponibles | El plan de Fincaraíz está lleno | Liberar o contratar cupos. Se reintenta una vez al día |
| `portal_hidden` | Proppit guardó el anuncio y no lo muestra; suele ser por superar el plan | Se reenvía sin destacar. Si sigue igual, revisar el plan |
| `portal_missing` | El portal ya no muestra un anuncio que figuraba publicado | Se vuelve a publicar solo |
| `listing_deleted` | El anuncio fue eliminado en Fincaraíz y no se puede reactivar | Se crea uno nuevo solo |
| Falta un dato (área, coordenadas, tipo) | El portal lo exige | Corregir la ficha. Se vuelve a revisar al editarla y una vez al día |

## Reglas

- Un retiro rechazado se reintenta cada hora.
- Las fechas de texto de WordPress (`cct_modified`) están en hora de Colombia; `fecha_actualizacion` es un número en UTC.
- En los lotes el área construida llega como «0»: se usa el área del terreno.
- La lectura diaria (02:30) corrige el registro cuando no coincide con lo que Fincaraíz o Proppit muestran. Ciencuadras se concilia cada 10 minutos.

## Proppit

- Se usan las rutas `/api/proppit/listings`. Las antiguas `/proppit/{país}/ads` se apagan el **10 de mayo de 2027**; solo quedan para averiguar el id de los anuncios anteriores al cambio. La primera lectura diaria guarda esos ids.
- Un anuncio nuevo queda «en proceso» hasta comprobar que se ve. Proppit pide hasta 30 minutos.
- `PROPPIT_BOOSTED_PLAN_LIMIT` (800): con ese número de destacados activos, los anuncios nuevos se envían sin destacar, porque Proppit oculta los que exceden el plan.

Especificación: <https://real-time.proppit.com/api/v2/docs> y su [historial de cambios](https://real-time.proppit.com/api/v2/changelog).
