# Contratos con los portales

En el panel, **Contratos** guarda qué se pagó a cada portal, hasta cuándo y cuánto trae de cada producto, y lo compara con lo usado.
Lo ve y lo edita solo quien administra destacados. Reportes lo entrega en `reportes/portales/cupos`.

## De dónde sale lo usado

`portals:contracts` lo calcula cada hora y al guardar, y lo deja en `portal_contracts.usage`.

| Producto | Fuente |
|---|---|
| Anuncios publicados | Última lectura diaria del portal |
| Finca Raíz: Asciende, Gold y Black | Lo que el portal informa libre en esa lectura, más lo registrado después |
| Finca Raíz: Etiquetas | Lo que el portal informa libre en esa lectura |
| Ciencuadras: Destacado y Ascendido | Lo último que alguien vio en su web, más lo registrado después |
| Proppit: Destacadas | Última lectura diaria |
| Proppit: Superdestacado | Inmuebles públicos marcados aquí |

Si no se sabe, queda en blanco: nunca en cero. «Quedarían sin usar» proyecta el ritmo del periodo y no sale al principio de él.

- **Cada mes:** el cupo se renueva (Finca Raíz, el 29).
- **Todo el contrato:** una sola cantidad para toda la vigencia (Ciencuadras).
- **A la vez:** el cupo vuelve al quitarlo (Proppit y los anuncios).

## Un registro por día

En el mismo cálculo se guarda la foto del día en `portal_quota_days`: contratados, usados, rechazados y en espera de cada producto. Cada hora se corrige la de hoy; las anteriores no cambian aunque se edite el contrato. Reportes la entrega en `reportes/portales/cupos` con `desde` y `hasta`. No se puede reconstruir hacia atrás: empieza el día en que se corre la migración.

Quitar un contrato no lo borra: queda con `archived_at`.

Instalar: `php artisan migrate --force --path=database/migrations/2026_12_22_000001_create_portal_contracts_table.php` y `php artisan migrate --force --path=database/migrations/2026_12_22_000004_create_portal_quota_days_table.php`
