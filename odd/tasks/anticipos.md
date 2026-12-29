# Advances and credit sales

Branch `feat/anticipos` (from `feat/cuotas-cobros`). Delivery: work-unit commits, no push.
Tests: `docker compose run --rm --no-deps -T app php artisan test`. Open accounting questions: `docs/dudas-contador-anticipos.md`.

## Specs (user story, verbatim where quoted)

- S1. "Puedo emitir una factura marcada como anticipo, ligada a una venta u orden." IGV only on the advance. "Una venta puede tener varios anticipos; cada uno es su propio comprobante." "La suma de anticipos nunca supera el total de la venta."
- S2. "Al emitir la factura final, el sistema lista los anticipos de esa venta y los descuenta." References each one, global advance discount, IGV only on the difference. "Un anticipo ya aplicado no se puede volver a aplicar en otra factura."
- S3. Contado or Crédito. "Si es Crédito, debo ingresar al menos una cuota con monto y fecha de vencimiento." Dates after the issue date.
- S4. "la suma de las cuotas debe ser igual al importe pendiente (total menos anticipos). Si no cuadra, el sistema bloquea la emisión antes de enviar al PSE."
- S5. Advances apply only within the same company and customer, inside a locking transaction.
- S6. Tests: "un anticipo + final contado, varios anticipos + final, final al crédito sin anticipo, anticipo + final al crédito en cuotas, cuotas que no cuadran (debe fallar), anticipo de otra empresa (debe fallar), y aplicación concurrente del mismo anticipo (solo una debe pasar)".

Approved design: advances hang from the order; document `total` is the amount to pay; advance line has no product; an advance is used only while its final document is numbered and standing.

## Tasks

- T1 (S3, S4) inline: require instalments. Done, bb28285; 427 tests passed.
- T2 (S1) inline: advance documents from an order. Done with T3.
- T3 (S2, S4, S5, S6) inline: deduction, provider JSON, print, concurrency. Done; AnticipoTest RED 10, then 438 passed; MySQL concurrency 8/8 (first run: the same advance was used by 8 invoices until orders were locked before any read).

## Log

- L1: user story pasted 2026-12-29 (quoted above); "Primero revisa cómo está modelado hoy el comprobante y propón el diseño [...] Espera mi confirmación."
- L2: "confirmo el dise;o pero escribe las dudas contable aparte".
- Engram mirror pending: saving is blocked in auto mode by a hook that changes the tool input.
