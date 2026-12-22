# Visitas, contactos y robot de portales

## De dónde salen los datos (revisado el 21 de diciembre de 2026)

| Portal | API | En su web |
|---|---|---|
| Finca Raíz | No entrega visitas ni contactos | Estadísticas (visitas y contactos por día) y Leads, con «Exportar» |
| Ciencuadras | No entrega visitas ni contactos | Mis leads, con «Descargar Leads». No muestra visitas |
| Proppit | No entrega visitas ni contactos | Inicio, Resultados (impresiones, visitas y contactos). Propiedades muestra las cifras por anuncio. Sin exportación a la vista |

En el panel, **Resultados** recibe esos archivos y las cifras del mes. El mismo archivo se puede subir varias veces sin duplicar.
No se guardan nombres, teléfonos ni correos: solo una huella con clave (`APP_KEY`) para reconocer a la misma persona. Si se cambia
`APP_KEY`, lo ya cargado deja de coincidir con lo nuevo.

Reportes lo entrega en `reportes/portales/resultados`.

Instalar: `php artisan migrate --force --path=database/migrations/2026_12_21_000003_create_portal_results_tables.php`

## Por qué canal llegó primero cada cliente

`portals:origins` lo calcula cada madrugada para las tareas de arriendo y venta del año y lo deja en `portal_origins`. Reportes lo
entrega en `reportes/portales/origen`. No cambia el medio de la tarea.

- Junta las llamadas de Comercial con los contactos que se cargan de cada portal. **Sin esos archivos casi no hay qué comparar:** en 2026,
  de 4.836 personas en las llamadas de arriendo solo 7 aparecen por más de un canal, porque se registra un solo contacto.
- Cuenta lo ocurrido hasta 60 días antes de la tarea y después de la tarea anterior de esa persona.
- `confirmed`: se sabe cuál fue primero. `ambiguous`: dos canales el mismo día sin hora (`same_day`), o un correo igual con otro teléfono
  que cambiaría el resultado (`identity`). `pending`: no hay contacto registrado; por ejemplo, una tarea abierta con una llamada de años atrás.
- Si un dato llega tarde y cambia el resultado, el anterior queda en `previous`. La regla lleva versión (`rule_version`).

Instalar: `php artisan migrate --force --path=database/migrations/2026_12_22_000003_create_portal_origins_table.php` y luego
`php artisan portals:origins` (`--dry-run` solo muestra el resumen).

## Por qué no hay un robot que entre solo

- **Finca Raíz**: sus términos piden abstenerse de usar scraping, bots y crawlers (<https://www.fincaraiz.com.co/informacion#terminos-y-condiciones>).
- **Ciencuadras**: sus términos prohíben robots y procedimientos automáticos para extraer contenido (cláusula 7) y permiten
  suspender la cuenta (cláusula 6) (<https://www.ciencuadras.com/terminos-y-condiciones>).
- **Proppit**: no se encontraron sus términos; hay que pedirlos.

Perder una de esas cuentas deja cientos de anuncios fuera. Por eso: lo que tiene API se automatiza (`DESTACADOS.md`), lo que tiene
exportación se carga en el panel, y lo demás se hace con una persona al frente. Con autorización escrita del portal esto se puede revisar.

## Mensaje para el asesor de cada portal

> Somos SKC SuCasa Inmobiliaria. Publicamos por integración y queremos automatizar dos tareas de nuestra propia cuenta:
> 1. Consultar las visitas y los contactos de nuestros anuncios.
> 2. Activar y quitar los destacados que ya tenemos contratados.
>
> ¿Tienen una API o un envío automático para esto? Si no lo tienen, ¿nos autorizan por escrito a hacerlo con una herramienta
> automática que use solo nuestra cuenta, y con qué límites?

A Finca Raíz, además: ¿cómo se quita un producto (`products`) de un anuncio por API?
