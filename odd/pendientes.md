# Pendientes a futuro

## Permiso propio para cambiar precios (anotado el 2026-12-22)

Pedido: "eso deberia darse el cambiar o no con un rol o permiso actualmetne no hay eso pero anotalo para el futuro cuando lleguemos a eso".

- Hoy: poder cambiar precios depende de `Permiso::GestionarProductos` (crear productos y cambiar precios del catálogo). No hay un permiso aparte para cambiar el precio al vender o cotizar.
- A futuro: un permiso o rol propio, para dejar que alguien cambie el precio en una venta o cotización sin darle el catálogo.
- Dónde se usa hoy: `ComprobanteForm::precioLibre`, `EmisionService::validar` y `CotizacionService`.

## Vender como SaaS (anotado el 2026-12-23)

Decidido: se vende como SaaS; el dueño de la plataforma da el acceso a cada empresa. Al llegar al tope del plan, por cliente se elige: "que sea por opcion algunas clientes cobrar el excedente y otros dejarlos en solo lectura hasta que paguen".

Propuesta (no confirmada): planes (usuarios, comprobantes por mes, precio), suscripción por empresa con vencimiento y pagos registrados a mano, aviso antes del tope, panel de plataforma, sin pasarela de pagos al inicio. En solo lectura no se borra nada, lo ya emitido se sigue consultando y los envíos pendientes a SUNAT se completan.
