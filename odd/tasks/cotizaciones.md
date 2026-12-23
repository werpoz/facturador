# Cotizaciones

Rama: feat/cotizaciones (desde feat/sucursales-y-precio-sin-igv) · Entrega: commits por unidad (sin push) · Pruebas: `docker compose run --rm --no-deps app php artisan test`
Espejo en Engram: pendiente (el control del modo automático no pudo revisar `mem_save`).

## Specs

- S1. "esto tambien genera un pdf porfavor": hoja imprimible igual que la vista previa de comprobantes (A4 y ticket); el PDF sale de "Guardar como PDF" del navegador, sin librería nueva. Marca visible de que no es un comprobante de pago.
- S2. "laversion de vista previa , me gusta": vista previa en panel lateral desde el listado.
- S3. "una cotizacion no se puede editar se vuelve a generar , osea se quema el numero": correlativo propio por empresa (COT-000001), inmutable al guardar, no se borra.
- S4. "se puede partir de una ya hecha": "Nueva versión" (la original queda reemplazada y ya no se convierte) y "Duplicar" (la original sigue vigente). Ambas muestran "Basada en COT-000012".
- S5. "copiados y con referencia  no actualizados o actulizados manual ya que se debe respetar el precio en ese momento": al partir de otra se copian los precios sin actualizarlos con el catálogo; se pueden editar a mano antes de guardar.
- S6. Convertir a boleta o factura crea un borrador con los precios cotizados. No se puede convertir dos veces. Si está vencida, avisa.
- S7. Validez de 15 días por defecto, editable. Sin SUNAT, sin stock, sin caja. Estado manual "Rechazada".

Supuestos (propuestos, no pedidos): quien no puede gestionar productos usa precios del catálogo, salvo los de la cotización de origen mientras esté vigente; una vencida solo la convierte o copia con precios antiguos quien gestiona productos.

## Tasks

- [x] T1 · datos y servicio (crear, numerar, inmutabilidad, convertir) · S3, S5, S6, S7 · inline · 271 pruebas pasan (antes 262)
- [x] T2 · pantallas, hoja imprimible y vista previa · S1, S2, S4 · inline · 276 pruebas pasan; formulario, guardado y vista previa vistos en el navegador

## Log

- L1 (2026-12-22): "bien el proyecto ahoram mismo siento que faltan cotizaciones que opinas de esa feature para el proyecto"
- L2: "esto tambien genera un pdf porfavor una cotizacion no se puede editar se vuelve a generar , osea se quema el numero pero se puede partir de una ya hecha que te parece"
- L3: "laversion de vista previa , me gusta revisa bien , por que si lo hay  , copiados y con referencia  no actualizados o actulizados manual ya que se debe respetar el precio en ese momento creo yo"
- L4: "hagamos la feature porfavor , algo mas que se me este pasando"
- Hallazgo: `EmisionService::validar` rechaza precios distintos del catálogo para quien no gestiona productos; un borrador convertido necesita aceptar los precios de su cotización.
- Línea base: 262 pasan. T1: 271 pasan; las 9 pruebas nuevas se escribieron después del código (sin RED previo).
- Verificación independiente: 2 bloqueantes (vendedor abarataba cambiando la unidad o la moneda). Corregidos; 4 pruebas en RED y luego GREEN, 280 pasan. Pendiente de decisión: renovar precios viejos encadenando duplicados y validez sin tope.
- Recheck: ambos bloqueantes corregidos. Risk: item 2 (precios por permiso), item 3 (validación de emisión compartida).
- L5: "cuando duplicas si puds cambiar los precios que pasa en el caso de uso que me equivoque al digitar y solo quiero cambiar un numero , haz pensando en eso"
- "Nueva versión" pasa a llamarse "Corregir" (S4); prueba de corregir un precio mal digitado; 281 pasan. Risk: none.
- Cierre (2026-12-23): conversión y ticket vistos en el navegador; botón del diálogo renombrado a "Crear borrador". Risk: none.
- "cotizaciones dice convertinda pero no dice en que se convirtio": columna y detalle "Convertida en" con enlace (S6). Risk: none.
