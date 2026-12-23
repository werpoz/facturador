# SaaS: planes, topes y solo lectura

Rama: feat/saas (desde main) · Entrega: commits por unidad (sin push) · Pruebas: `docker compose run --rm --no-deps app php artisan test`
Espejo en Engram: pendiente (el modo automático no pudo revisar `mem_save`).

## Specs

- S1. "venderlos como un saas , yo le doy acceso y este puede utilizarlo": solo el superadmin gestiona planes, suscripciones y pagos (registrados a mano).
- S2. "que sea por opcion algunas clientes cobrar el excedente y otros dejarlos en solo lectura hasta que paguen".
- S3. "que el topo sea custom": tope, usuarios, precio y precio de excedente se ajustan por cliente; el plan solo da los valores iniciales.
- S4. "si el proovedor cobra las gruias de remision": el consumo cuenta comprobantes y guías.
- S5. Aviso al cliente cerca del tope o del vencimiento.

Supuestos (propuestos, no pedidos): empresa sin suscripción sigue sin límites; el periodo mensual corre desde la fecha de inicio; cuenta todo documento numerado (también rechazados y simulados); reintentar no vuelve a contar; vencida queda en solo lectura sea cual sea la opción; anular siempre se permite; en solo lectura tampoco se crean clientes, productos, series, usuarios ni compras; los superadmin no cuentan como usuarios del plan.

## Tasks

- [x] T1 · datos, consumo, tope y solo lectura · S2, S3, S4 · inline · 289 pasan (pruebas escritas tras el código)
- [x] T2 · panel de plataforma y límite de usuarios · S1, S3 · inline · 294 pasan
- [x] T3 · aviso al cliente · S5 · inline · 295 pasan

## Log

- L1 (2026-12-23): "venderlos como un saas , yo le doy acceso y este puede utilizarlo , fijate en buho un facturador de peru"
- L2: "que sea por opcion algunas clientes cobrar el excedente y otros dejarlos en solo lectura hasta que paguen"
- L3: "que el topo sea custom,  si el proovedor cobra las gruias de remision"
- Verificación independiente: 4 bloqueantes (bitácora de otra empresa, duplicar en solo lectura, anular con nota de crédito, series/sucursales/usuarios ocultos). Corregidos con pruebas en RED y luego GREEN; 301 pasan. Las notas de crédito no las frena la suscripción (sí cuentan para el consumo). Risk: item 2 (permisos), item 3 (emisión y permisos compartidos).
- Recheck: B1-B4 corregidos; el arreglo de B3 dejaba crear clientes en solo lectura, corregido; 302 pasan.
- Pendiente (no bloqueante): probar el tope con dos ventas simultáneas en MariaDB; el límite de usuarios no tiene bloqueo; el excedente solo muestra el periodo anterior, aunque ya esté cobrado.
- L4: "pense que seria algo como a http://127.0.0.1:8000/backoffice" y "si porfavor": panel aparte en /backoffice (solo superadmin) con alta de empresa y administrador en un paso. 305 pasan. Risk: item 2 (acceso a un panel nuevo).
- L5: "el backoffice se ve vacio no crees par un saas" y "dale porfavir" (a: inicio con indicadores y ficha del cliente). Escritorio (cobrado, excedente, activos/por vencer/solo lectura, para atender, cobros y documentos por mes) y ficha (suscripción, empresa, usuarios, pagos). 308 pasan; visto en el navegador sin suscripciones cargadas. Risk: none (mismo control de acceso del panel; vendedor recibe 403 en ambas). Fuera de alcance: suspender, días de gracia, reenviar invitación.
