# Lectura diaria del catálogo de los portales

`php artisan portals:read-catalog` consulta los anuncios visibles en Ciencuadras, Fincaraíz, Proppit y Mercado Libre y guarda lo que ve. **Solo consulta: no publica, no actualiza y no retira anuncios.** Los datos los usa la API de Reportes (`reportes/portales/lectura`).

Corre sola todos los días a las 2:30 a. m. (hora de Colombia) con el cron de `schedule:run` que ya existe.

## Instalar en el servidor

Desde la carpeta del backend:

```bash
git status --short          # no debe haber cambios propios del servidor sin guardar
git pull --ff-only
php artisan migrate --force --path=database/migrations/2026_12_21_000001_create_portal_catalog_reading_tables.php
composer dump-autoload --optimize   # solo si el servidor usa autoload optimizado
php artisan config:clear && php artisan route:clear
php artisan portals:read-catalog --dry-run   # consulta los portales sin guardar nada
php artisan portals:read-catalog             # primera lectura
```

La migración solo crea tres tablas nuevas. Usar `--path` para no ejecutar otras migraciones pendientes. No usar `--seed` ni `migrate:fresh`.

Las tablas deben quedar en la misma base que lee Reportes (`DB_DATABASE`, donde está `property_sync_statuses`).

## Tablas

| Tabla | Contenido |
|---|---|
| `portal_catalog_readings` | Una fila por lectura y portal: resultado, cobertura, cupo informado por el portal y error |
| `portal_catalog_listings` | Una fila por anuncio (referencia exacta del portal): código, operación, precio, copias, primera y última vez visto, fecha de retiro |
| `portal_catalog_changes` | Una fila por cambio: visible, precio, administración, fotos, copias, operación |

## Reglas

- **Repetir la lectura no duplica anuncios.** Se identifican por portal, ambiente y referencia.
- **Si una lectura falla, se conserva la última válida.** También se descarta si trae menos de la mitad de los anuncios que había (con 20 o más).
- **Ciencuadras:** `consult-all-properties` **no es una lista de activos**: también trae anuncios inactivos y eliminados. Por eso se consulta el estado de cada uno (`consult-property`). Comprobado con las fichas públicas el 21 de diciembre de 2026: `Activo` se ve, `Inactivo` muestra «ya no está disponible» y `Eliminado` no existe. Tarda unos minutos. Si no responde el 10 % o más, la lectura se descarta.
- **Códigos de Ciencuadras:** al actualizar enviando un código con `P`, el portal le agrega otra (`P123` pasa a `PP123`, con el mismo ID interno). El anuncio es el mismo, no una copia. El límite del portal es de 20 caracteres.
- Con una lectura reciente (36 horas), `ciencuadras:reconcile-active` deja de marcar como publicados los que no se ven y los pasa a error, sin volver a publicarlos.
- **Fincaraíz:** `GET /listing` no siempre trae todo lo que ocupa cupo. Si no cuadra con el cupo usado, la cobertura es `partial` y no se da ningún aviso por retirado.
- **Proppit:** no ofrece un listado. Se consulta cada referencia registrada; solo un 404 o 410, o un estado inactivo, cuenta como retirado. Un error del servidor no.
- **Mercado Libre:** todos los anuncios activos de la cuenta conectada, con su paquete.
- Si un portal falla, los demás se leen igual y el comando termina con código de error.

Un solo portal: `php artisan portals:read-catalog --portal=proppit`.
