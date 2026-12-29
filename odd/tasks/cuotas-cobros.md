# Credit instalments and collections

Branch `feat/cuotas-cobros` (from `feat/preventa-pedidos`). Delivery: work-unit commits, no push.
Tests: `docker compose run --rm --no-deps -T app php artisan test`.

## Specs

- S1. A credit sale can have instalments, each with amount and due date ("cuotas"). They must add up to the total and all are sent to Gior. With no instalments, one due date means one instalment (current behavior).
- S2. "Registrar pago" on a sale (date, amount, method), with no "¿Pago recibido?" confirmation. Shows paid, balance and overdue instalments; each payment covers the oldest instalment first.
- S3. The printed document shows the payment condition, the instalments and the payments.
- S4. Out of scope: advances ("anticipo", seen in F001-130/131).

Assumptions: collections apply to credit sales only; a mistaken payment can be voided by whoever can issue notes; a credit note lowers the balance; refunds are not handled; issued credit documents without instalments count as one.

## Tasks

- T1 (S1, S3) inline: instalments table, form, validation, Gior, print. Done, cd86f08; 417 tests passed (tests written after the code).
- T2 (S2, S3) inline: payments, balance, sale screens, print. Done; CobroVentaTest RED 8/8, then 425 tests passed.

## Log

- L1: "ahora en ventas , falta condicion de pago y credito a coutas , que opinas tambien tengo unos xml y pdf para que te guies"
- L2: "avanza porfavor o tienes dudas" (approves: instalments, collections and print; advance left out).
- Engram mirror pending: saving is blocked in auto mode by a hook that changes the tool input.
- Independent verifier: no blockers, S1-S4 met. Fixed one advisory (payment could not be voided, 588b462; 426 tests passed).
- Open: debit note amounts are not in the schedule; no duplicate-payment guard; MySQL and browser not checked.
