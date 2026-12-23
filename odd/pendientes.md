# Pendientes a futuro

## Permiso propio para cambiar precios (anotado el 2026-12-22)

Pedido: "eso deberia darse el cambiar o no con un rol o permiso actualmetne no hay eso pero anotalo para el futuro cuando lleguemos a eso".

- Hoy: poder cambiar precios depende de `Permiso::GestionarProductos` (crear productos y cambiar precios del catálogo). No hay un permiso aparte para cambiar el precio al vender o cotizar.
- A futuro: un permiso o rol propio, para dejar que alguien cambie el precio en una venta o cotización sin darle el catálogo.
- Dónde se usa hoy: `ComprobanteForm::precioLibre`, `EmisionService::validar` y `CotizacionService`.
