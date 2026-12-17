# Guía de remisión remitente (GRE, tipo 09)
Objetivo: emitir guías de remisión remitente a SUNAT vía Gior/Sendfact, desde un comprobante o a mano.
Rama: feat/sucursales-y-precio-sin-igv · Entrega: commits por unidad en la rama (sin push) · Pruebas: `docker exec facturador-app-1 php artisan test`

## Specs
- S1 "agrega guia de remision" — alcance asumido (confirmar): solo GRE **remitente** (tipo 09). La del transportista (31) queda fuera.
- S2 (asumido) Modalidad de traslado: 02 privado (vehículo y conductor propios: placa, DNI, nombres, apellidos, licencia) y 01 público (transportista con RUC y razón social).
- S3 (asumido) Motivos: 01 venta, 02 compra, 04 traslado entre establecimientos de la misma empresa, 13 otros (con descripción).
- S4 (asumido) Se crea a mano o desde un comprobante aceptado (precarga destinatario, ítems y documento relacionado).
- S5 (asumido) Serie propia tipo 09 con prefijo T (por sucursal); punto de partida por defecto = dirección de la sucursal.
- S6 (asumido) Envío asíncrono como el resto: firmar → enviar → consultar estado hasta que SUNAT responda (las guías devuelven el CDR en la consulta). Estados: reutiliza EstadoComprobante (borrador, pendiente, aceptado, rechazado, error).
- S7 (asumido) La guía NO mueve stock (el stock lo mueve la venta/compra; el sistema no lleva stock por sucursal).
- S8 Reutiliza avisos (AvisoComprobante), tope de reintentos y vigilante como los comprobantes.
- S9 Formato Gior (Examples/Minimal/Guia Remitente Simple.json): numeracion, fecha_emision, hora_emision, remitente, destinatario (tipo/num/denominacion), motivo_traslado, peso_bruto_total_carga + unidad (KGM), modalidad_traslado, fecha_inicio_traslado, placa/conductor, punto de partida y llegada (ubigeo + dirección), items (cantidad, unidad_medida, descripcion, codigo).

## Tasks
- T1 (S5,S9) Datos: migraciones guias_remision + items, TipoComprobante::Guia, enums motivo/modalidad, modelos, series T — route: inline — hecho (commit feat(guias) data+service)
- T2 (S6,S9) Servicio y proveedor: GuiaService, job, Gior (firmar/enviar/consultar), Fake, vigilante — route: inline — hecho (14 pruebas GuiaRemisionTest)
- T3 (S2-S4) Pantallas Filament: formulario, listado, detalle, acciones, "Generar guía" desde comprobante — route: inline — hecho (4 pruebas de pantalla)
- T4 Impresión de la guía — route: inline — hecho (sin QR: no verifiqué el formato de QR de la GRE)
- T5 Pruebas + corrida real contra el demo de Sendfact — route: inline — pruebas hechas (260 verdes); corrida real PENDIENTE: SUNAT devuelve 502 al enviar

## Log
- L1 2026-12-17 (usuario): "vale te doy otra tarea, agrega guia de remision"
- L2 2026-12-17: tamaño = grande (varias unidades, no se retoma solo desde el diff). Sin razón de escritor delegado (unidades dependientes): trabajo inline, commits por unidad. Alcance S1–S8 asumido por mí; se informa al usuario al cerrar cada unidad.
- L3 2026-12-17: sonda real en el demo de Sendfact: /sign de la guía OK (formato Minimal confirmado); /send devolvió 502 de SUNAT (api-seguridad.sunat.gob.pe no disponible) dos veces. Aceptación real pendiente de reintentar al final (T5). document_status 5 en guías = error transitorio de SUNAT: se trata como "seguir esperando", no como rechazo.
- L4 2026-12-17: corrida real T001-00007401 por la app: firma OK, envío 502 de SUNAT (api-seguridad.sunat.gob.pe). La app lo trata bien: queda en Error y reintenta con espera, no se rechaza. Falta ver una aceptación real cuando SUNAT responda.
