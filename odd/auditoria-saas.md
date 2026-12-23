# Auditoría para producción (2026-12-23, feat/backoffice cf6bc86)

Solo análisis, sin cambios. "Reproducido" = probado en copia temporal con PSE simulado; "leído" = inferido del código.

## A. Bloquean la venta
- [ ] A1 Robo de cuenta: el perfil permite cambiar el correo sin verificar; "Nueva empresa", invitaciones y `crear-admin` adjuntan la cuenta existente. (reproducido)
- [ ] A2 Los comprobantes en beta de Gior se imprimen sin advertencia y quedan mezclados al pasar a producción. (reproducido)
- [ ] A3 El admin del cliente puede cambiar el RUC después de emitir: se pierden las descargas XML y lo viejo se imprime con el RUC nuevo. (reproducido)
- [ ] A4 No hay despliegue de producción: Dockerfile solo con pdo_sqlite, `artisan serve`, sin programador ni .dockerignore, correo en `log`. (leído)
- [ ] A5 No se confía en el proxy HTTPS: URLs http y todos comparten el límite de intentos de acceso. (reproducido)
- [ ] A6 Sin respaldos de base, XML/CDR ni APP_KEY. (leído)
- [ ] A7 Sin doble factor, ni siquiera en el backoffice. (leído)

## B. Arreglar pronto
- [ ] B1 No se guardan XML/CDR de guías ni la respuesta de anulaciones (bloqueante si se venden guías).
- [ ] B2 Empresa nueva sin suscripción queda sin límites y no aparece en "Para atender".
- [ ] B3 El primer pago puede regalar un mes.
- [ ] B4 El excedente puede perderse o mostrarse mal; los pagos no se anulan.
- [ ] B5 El punto de venta puede emitir dos veces.
- [ ] B6 Si falla el correo de invitación queda una cuenta huérfana.
- [ ] B7 Borrar datos de prueba rompe la numeración de guías.
- [ ] B8 El tope puede excederse con ventas simultáneas en MySQL (no probado); usuarios sin bloqueo.
- [ ] B9 Tiempos de espera de la cola menores que los del PSE; un solo worker para todos.
- [ ] B10 Sin monitoreo ni alertas para el dueño.
- [ ] B11 Sin exportación de datos del cliente ni suspensión.
- [ ] B12 Avisos de `composer audit` en symfony/routing (revisar de nuevo).

## C. Opcional
Colisión al anular en simultáneo; índice en `emitido_at`; selectores que cargan todo el catálogo; README desactualizado.

## Decisiones del dueño
Alojamiento, dominio, MariaDB/MySQL, SMTP, almacenamiento de respaldos; gracia, suspensión, primer mes, cobro del excedente, si se venden guías; retención legal y términos (con contador); retención de XML/CDR en Gior.

## No cubierto
MySQL real, Gior/SUNAT reales, carga, interfaz en navegador, CI de la rama, archivos .env.
