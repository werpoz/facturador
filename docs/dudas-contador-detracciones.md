# Consultas para el contador: detracciones

Mientras no haya respuesta, el sistema aplica la opción indicada en "Mientras tanto".

1. **Códigos y porcentajes.** ¿Cuáles usan nuestros servicios (por ejemplo, desarrollo web) y qué porcentaje está vigente?
   - Mientras tanto: la tabla se carga con 022 y 037 al 12 % y 019 al 10 %, tomados de fuentes no oficiales. Revisar antes de producción.
2. **Redondeo en el XML.** El depósito va sin decimales (SUNAT, preguntas frecuentes). ¿El XML lleva 141.60 o 142?
   - Mientras tanto: 142.
3. **Factura en dólares.** ¿El neto en dólares es el total menos el porcentaje en dólares, o menos los soles redondeados reconvertidos?
   - Mientras tanto: total menos el porcentaje en dólares; el depósito se informa aparte en soles.
4. **Anticipos.** ¿Cada anticipo lleva detracción aunque sea menor a S/ 700, si la operación completa los supera?
   - Mientras tanto: sí.
5. **Dos códigos distintos en una factura.** ¿Cuál se declara?
   - Mientras tanto: no se permite emitir.
6. **Excepciones** (comprobante que no sustenta crédito fiscal, cliente no domiciliado, sector público).
   - Mientras tanto: el usuario desactiva la detracción indicando el motivo.
7. **Medio de pago** (catálogo 59) que debe declararse en el XML.
   - Mientras tanto: 001, depósito en cuenta.
8. **Tipo de cambio.** La norma indica venta SBS de la fecha del IGV o del depósito, lo que ocurra primero.
   - Mientras tanto: el usuario lo escribe en la factura.
9. **Nota de crédito parcial sobre una factura detraída.** ¿Se reduce la detracción en proporción a la nota?
   - Mientras tanto: la detracción se mantiene completa y la nota solo reduce el saldo que cobra el emisor.
