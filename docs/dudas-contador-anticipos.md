# Consultas para el contador: anticipos y ventas al crédito

Contexto: el sistema va a emitir facturas y boletas por anticipos, y una factura final que los descuenta,
al contado o al crédito en cuotas. Ejemplo: un servicio de S/ 1,000.00 más IGV, con uno o varios adelantos.

Mientras no haya respuesta, el sistema aplica la opción indicada en "Mientras tanto".

## 1. Detracción (urgente)

¿Los servicios que facturamos (por ejemplo, desarrollo de una página web) por más de S/ 700 están sujetos a
detracción? De ser así, ¿con qué código y porcentaje? ¿Se aplica sobre cada anticipo y sobre la factura final?

- Por qué importa: cambia el importe neto pendiente que se declara en las cuotas.
- Mientras tanto: ver `dudas-contador-detracciones.md`.

## 2. Anular o devolver una factura final que ya descontó anticipos

Venta de 590.00, anticipo de 177.00, factura final de 413.00. Si se anula toda la venta, ¿se emite una nota de
crédito sobre la factura final por 413.00 y otra sobre el anticipo por 177.00, o de otra forma?

- Mientras tanto: la nota de crédito sobre la factura final no puede superar 413.00, y no se puede anular un
  anticipo ya aplicado.

## 3. Devolución de un anticipo

Si el servicio no se presta y se devuelve el dinero, total o parcialmente, ¿qué motivo lleva la nota de crédito?

- Mientras tanto: se permite la nota de crédito sobre un anticipo que todavía no se aplicó.

## 4. Anticipo por el 100 %

¿Se emite una factura final en 0.00 cuando los anticipos cubren el total? ¿O basta con las facturas de anticipo?

- Mientras tanto: la suma de los anticipos debe ser menor que el total del pedido, y la factura final cobra la diferencia.

## 5. Mezcla de boleta y factura (resuelto)

Confirmado el 2026-12-29: los anticipos y el comprobante final son del mismo tipo (factura o boleta) y del mismo cliente.

- El sistema lo exige al crear cada anticipo, al convertir el pedido y al emitir.

## 6. IGV en servicios

Confirmar que en los servicios el IGV del anticipo nace al emitir el comprobante o al cobrar, lo que ocurra
primero.

## 7. Descuento por anticipo

Confirmar los códigos del catálogo 53 (04 gravado, 05 exonerado, 06 inafecto). Salen de copias de las reglas de
validación de SUNAT, no de su sitio oficial, y todavía no se probaron contra el PSE.

## 8. Boletas sin identificar al cliente

Con anticipos, una venta de 1,180.00 puede emitirse como dos boletas (600.00 y 580.00) a un cliente sin documento,
aunque sobre S/ 700.00 una sola boleta exige identificarlo. ¿Debe exigirse el documento cuando el total del pedido
supera S/ 700.00?

- Mientras tanto: cada comprobante se valida por separado.
