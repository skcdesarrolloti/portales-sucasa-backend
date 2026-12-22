# Pendientes de portales y destacados

Corte: 22 de diciembre de 2026. Al cerrar un punto, se borra de aquí y se explica en el documento de su tema.

## 1. Comprobar que quedó funcionando

- [ ] **Primera corrida sola del agente de destacados** (miércoles 23-dic, 7:30 a. m.). El cron del hosting estaba en `0 0 * * *`
  (7:00 p. m.) y nunca había corrido. Debe decir `30 12 * * 1-5`, porque el servidor usa hora UTC, y no debe quedar la línea vieja.
  - Se comprueba con los correos del agente, las solicitudes nuevas y las 9 pendientes de Finca Raíz no publicadas allá, que debe cancelar.
  - Debe pedir también con los **Destacado Black** libres (21 de 28) y con los **Asciende** que falten (19 de 56). Finca Raíz renueva el
    29 y lo que no se use se pierde.
- [ ] **Últimas 10 etiquetas de Finca Raíz**: enviadas el 22-dic a la 1:00 p. m. Si el portal no las muestra en 6 horas quedan en `review` y
  se miran en la oficina virtual.
- [ ] **WhatsApp del agente**: confirmar que Meta aprobó `scm_destacados_agente_funcionario_v1`. Sin eso solo llega el correo.

## 2. Esperando a los portales

- [ ] **Ciencuadras, API de destacados.** Su equipo de desarrollo la va a hacer. Al tener la documentación: hacer un puente como
  `FincaraizHighlightBridge`. Mientras tanto se activan a mano en su web y se marcan en Por activar.
- [ ] **Proppit, clave de la API para CRM** (crms@lifullconnect.com). Es solo de consulta: cierra y libera cupos sola, pero no activa.
  Ya está programado: faltan `PROPPIT_CRMS_CLIENT_ID` y `PROPPIT_CRMS_CLIENT_SECRET` en `.env`, probar con
  `php artisan proppit:sync-highlights --dry-run` y encender `PROPPIT_HIGHLIGHTS_SYNC=true`.
- [ ] **Finca Raíz**: preguntar cómo se quita un producto o una etiqueta por la API. No está documentado.
- [ ] **Visitas y contactos por API**: ninguno de los tres los entrega. El mensaje para pedirlos está en `RESULTADOS.md`.

## 3. Decisiones y datos de SuCasa

- [ ] **Cupo de anuncios en Finca Raíz**: 700 de 700 ocupados y 946 inmuebles públicos. 226 registros están en error por falta de cupo.
  Hay que ampliar el plan o decidir cuáles van primero.
- [ ] **Valor y factura de Ciencuadras** (Plan Cuadra Todo, 3 meses, vence el 4-feb-2027), en el panel, Contratos.
- [ ] **Contratos anteriores** de Finca Raíz y Proppit: sin ellos el costo por búsqueda y por entrega de 2026 sale en blanco.
- [ ] **Compra de $123.495,40 en Proppit** (30 créditos de Matching Leads, 22-dic): averiguar quién la hizo.
- [ ] **Superdestacados activados por fuera en Proppit**: acordar que todos se pidan por el dashboard comercial. Mientras tanto, usar
  «Comparar con Proppit».
- [ ] **54809 y 85473** (Kellys): tienen contrato de arriendo entregado, sin recibo, y siguen anunciados.
- [ ] **Mercado Libre**: la cuenta no está conectada. Decidir si se usa; tiene 90 cupos internos sin repartir.
- [ ] **Cupos del agente**: usa todos los libres. Quien quiera escoger los suyos los pide antes de las 7:30 a. m. Se ofreció reservar la
  mitad para el funcionario y el 22-dic se decidió dejarlo así.

## 4. Cada mes

- [ ] Descargar de cada portal los **contactos** y las cifras de **visitas**, y cargarlos en el panel, **Resultados**. Hoy hay cero cargados:
  sin ellos no se ven visitas ni contactos por portal, y casi no se puede saber qué canal llegó primero.
- [ ] Copias repetidas en Ciencuadras: correr `php artisan ciencuadras:duplicates`. Se desactivan a mano en su web, con autorización.

## 5. De la auditoría de portales y atribución (21-dic-2026)

Hecho: cupos frente a contratos, lectura diaria de los portales, anuncios con su error, primer canal por búsqueda y resultados por portal.

Falta:

- [ ] **Oportunidades de propietarios** (sección 8): separar las 568 tareas por modalidad, ubicar las 125 sin captación y las 69 perdidas,
  y distinguir captación nueva de recaptación.
- [ ] **Exposición por anuncio y por día** (vistas, contactos y tiempo destacado): depende de lo que entreguen los portales.
- [ ] **Prueba de cuatro semanas** con anuncios comparables, para saber si destacar trae más búsquedas. Hasta entonces no está demostrado que
  usar todos los cupos produzca las 744 tareas adicionales.
- [ ] **Hora real del contacto**: solo 119 de 2.189 búsquedas la tienen; en las demás se sabe el día, no la hora.
- [ ] **Campaña y gestor de Mercadeo**: los paneles no los guardan todavía.
- [ ] **Casos de prueba** (sección 7): repasar con datos reales la tarea 9975, el empate sin hora y la persona con dos búsquedas.

## 6. Técnicos

- [ ] **Unas 20 fichas con errores**: en Finca Raíz, sin tipo de inmueble (6), sin fotos (5) y con fotos o datos rechazados (11);
  en Ciencuadras, 12 registros en error por revisar.
- [ ] **Proppit retira las rutas `/ads` el 10-may-2027.** El código ya usa las nuevas; falta comprobar en el servidor que ningún anuncio
  dependa de las viejas.
- [ ] **Fichas en wp-admin**: guardar una ficha con el formato viejo borra interiores, exteriores y alrededores. Copiarla antes de guardar.

## Dónde está cada cosa

| Tema | Documento |
|---|---|
| Destacados y etiquetas en los portales | `DESTACADOS.md` |
| Agente que pide destacados | `docs/destacados-agente.md`, en el repositorio del dashboard comercial |
| Contratos y cupos | `CONTRATOS.md` |
| Visitas, contactos y primer canal | `RESULTADOS.md` |
| Lectura diaria de los portales | `LECTURA_CATALOGO.md` |
| Publicar, actualizar y retirar | `SINCRONIZACION.md`, `FINCARAIZ.md`, `CIENCUADRAS.md` |
