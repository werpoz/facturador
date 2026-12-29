# Detractions (SPOT)

Branch `feat/detracciones` (from `feat/anticipos`). Delivery: work-unit commits, no push.
Tests: `docker compose run --rm --no-deps -T app php artisan test`. Test-first. Open questions: `docs/dudas-contador-detracciones.md`.

## Specs (user story, verbatim where quoted)

- S1. "La detracción aplica a bienes y servicios de la lista de SUNAT cuando la operación supera S/ 700 (si es exactamente 700, no aplica)." "Aplica a facturas entre empresas, no a boletas." "No depende de la forma de pago: aplica igual al contado, con anticipos o en cuotas."
- S2. "En la factura hay un interruptor \"Sujeta a detracción\"." "Si el producto o servicio está configurado con un código de detracción y el total supera S/ 700, el interruptor se activa solo, con un aviso. El usuario puede desactivarlo indicando el motivo." "En una boleta el interruptor no aparece." "Al activarlo, el usuario elige el tipo de bien o servicio (catálogo 54 de SUNAT) y el sistema propone el porcentaje correspondiente."
- S3. "Cada empresa (RUC) registra su número de cuenta de detracciones del Banco de la Nación. Sin cuenta, no se puede emitir una factura con detracción." "Cada producto o servicio puede tener un código de detracción por defecto." "La tabla de códigos y porcentajes es editable por un administrador". "ninguna empresa ve ni usa la de otra."
- S4. "Monto de detracción = porcentaje sobre el importe total con IGV." "La detracción se expresa siempre en soles. Si la factura es en dólares, se convierte con el tipo de cambio del día de emisión." "Mostrar en pantalla y en el PDF: total, monto de detracción y neto a pagar al emisor."
- S5. XML: "Tipo de operación \"operación sujeta a detracción\". Leyenda \"Operación sujeta a detracción\". Bloque de detracción con: código del bien o servicio, número de cuenta del Banco de la Nación, porcentaje y monto."
- S6. "cada factura de anticipo que supere el umbral de la operación lleva su propia detracción proporcional. Revisar que la factura final no duplique la detracción ya aplicada."
- S7. "Al crédito: el monto neto pendiente de pago es el total menos la detracción, y la suma de las cuotas debe ser igual a ese neto. Si no cuadra, se bloquea la emisión."
- S8. Tests: "Factura de servicio por 1.180 con detracción al 12% (monto y neto correctos). Factura por exactamente 700 (no debe activar la detracción automática). Boleta (no debe permitir detracción). Factura en dólares (detracción convertida a soles). Factura al crédito con detracción y cuotas que suman el neto (pasa) y que no lo suman (falla). Empresa sin cuenta de detracciones (no debe permitir emitir). Anticipo + factura final con detracción, sin doble cálculo."

Approved design (assumptions, pending the accountant): deposit rounded to whole soles; net = total - deposit in PEN, total - total x rate in USD; threshold applies to the whole operation (order total when advances exist); different codes on one invoice block emission; the deposit is not part of what the issuer collects; exchange rate typed by hand. Phase 2 (deposit receipt tracking) is out of scope.

## Tasks

- T1 (S3) inline: schema, code catalogue, company account, product code. Done (445 tests green with T1).
- T2 (S1, S4, S6, S7) inline: calculation, emission rules, instalments, receivables. Done (459 tests).
- T3 (S5, S4) inline: provider JSON and print. Done (462 tests).
- T4 (S2) inline: invoice form. Done (464 tests; browser check, MariaDB run and Gior demo pending).

## Log

- L1: user story pasted 2026-12-29 (quoted above); "Primero revisa cómo está modelado hoy el comprobante y propón el diseño [...] Espera mi confirmación. Si una regla de SUNAT no está clara, dilo en vez de suponerla; la confirmo con mi contador."
- L2: "dale por el momento" (design approved, 2026-12-29).
- Engram mirror pending: saving is blocked in auto mode by a hook that changes the tool input.
- L3 (2026-12-29): independent verification found B1 (POS collected the full total), B2 (stale code after changing lines), B3 (copy kept the exchange rate), plus the order-total threshold. Fixed, 6 RED then 470 green. Accepted limits: a saved omission reason suppresses later suggestions; an old draft keeps its rate; POS screen fixed in a second correction (recheck failed on change due); 471 green, not rechecked independently.
