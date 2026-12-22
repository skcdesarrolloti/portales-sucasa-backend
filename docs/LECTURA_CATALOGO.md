# Lectura diaria del catálogo de los portales

`php artisan portals:read-catalog` consulta los anuncios visibles en Ciencuadras, Fincaraíz, Proppit y Mercado Libre y guarda lo que ve. **Solo consulta los portales: no publica, no actualiza y no retira anuncios.** Después corrige el registro local de Fincaraíz y Proppit si no coincide con lo que se ve. Los datos los usa la API de Reportes (`reportes/portales/lectura`).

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
- **Ciencuadras:** `consult-all-properties` es la lista de anuncios publicados (manual v3.10, sección 3.7) y es lo único que decide qué se ve. `consult-property` **no sirve para eso**: si hay dos anuncios con el mismo código devuelve el viejo y lo da por inactivo o eliminado aunque el nuevo esté publicado. Comprobado el 21 de diciembre de 2026 con la búsqueda pública por código: 65 de 65 referencias del inventario se veían, 55 de ellas «inactivas» o «eliminadas» según `consult-property`. Solo se usa para agregar operación y precio.
- **Códigos de Ciencuadras:** el portal puede cambiar el código de un anuncio agregándole una `P` (`P123` pasa a `PP123`). Un inmueble puede tener varias copias publicadas a la vez. El límite del portal es de 20 caracteres.
- **Fincaraíz:** `GET /listing` no siempre trae todo lo que ocupa cupo. Si no cuadra con el cupo usado, la cobertura es `partial` y no se da ningún aviso por retirado.
- **Proppit:** no ofrece un listado. Se consulta cada referencia registrada; un 404, un 410 o el estado `unpublished` (guardado, pero sin mostrarse) cuentan como no visible. Un error del servidor o «not processed yet» no cuentan.
- **Mercado Libre:** todos los anuncios activos de la cuenta conectada, con su paquete.
- Si un portal falla, los demás se leen igual y el comando termina con código de error.

Un solo portal: `php artisan portals:read-catalog --portal=proppit`.
