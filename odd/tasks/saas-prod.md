# SaaS listo para producción (bloqueantes de código)

Rama: feat/saas-prod · Sin push · Pruebas: `docker compose run --rm --no-deps -T app php artisan test` · Origen: odd/auditoria-saas.md

## Specs
- S1 (A1) Una cuenta no se puede apropiar del correo de otra: cambio de correo con confirmación; `crear-admin` no promueve sin confirmar.
- S2 (A2) Lo emitido en demo o simulado se imprime como prueba; en producción no se emite mientras existan.
- S3 (A3) El RUC queda fijo cuando hay documentos emitidos.
- S4 (A7) Doble factor disponible en ambos paneles; obligatorio en el backoffice en producción (`BACKOFFICE_MFA`).
- S5 (B2, B5, B6, B7) Sin suscripción aparece en "Para atender" y el alta puede asignar plan; el punto de venta no cobra dos veces; una invitación fallida no deja cuenta huérfana; borrar pruebas incluye guías.

## Tasks
- [x] T1 · S1-S5 · inline · 8 pruebas en RED, luego 316 pasan

## Log
- L1: "puedes lanzar un agente opus para ver porfavor , analiar el saas y que sea listo para prod"; "si porfavor" a arreglar robo de cuenta, RUC, modo demo, doble factor y los arreglos chicos.
- Pendiente: B3 (primer mes) es decisión del dueño; datos del emisor (nombre, dirección) no se congelan por documento; documentos anteriores sin `pse_entorno` usan el entorno actual de la empresa; registro abierto no verifica correo (apagado por defecto).
- Risk: item 1 (migración, borrado de datos de prueba ampliado), item 2 (acceso), item 3 (emisión).
- Verificación independiente: 2 bloqueantes (una guía/factura de demo podía enviarse a producción y luego borrarse como prueba; un error inesperado dejaba bloqueado el punto de venta). Reproducidos con pruebas en RED y corregidos; 318 pasan. Ahora cualquier documento con entorno sellado distinto al actual pasa a revisión (facturas, guías y bajas).
- Avisos sin corregir: filas anteriores sin `pse_entorno` (rellenar antes de salir si hubo comprobantes en demo); una factura real en Error no se reintenta mientras haya documentos de demo; en el backoffice el doble factor solo se puede activar desde el panel cliente si `BACKOFFICE_MFA=false`.
