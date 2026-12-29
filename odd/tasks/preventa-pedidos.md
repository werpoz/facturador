# Pre-sales: orders (Pedidos) and optional stock reservation

Branch: feat/preventa-pedidos · Delivery: commits on the branch, no push · Tests: `docker compose run --rm --no-deps -T app php artisan test` (baseline: 389 passed)

## Specs

- S1. New menu group "Preventa" above "Ventas", holding "Pedidos" and "Cotizaciones".
- S2. Per-company setting next to "No permitir vender sin stock": "Reservar stock en pedidos", off by default. Off: an order does not touch stock. On: it sets quantities aside (available = physical stock − reserved). Reserving writes no kardex movement.
- S3. An order is created from scratch or from a quote. States: pendiente, atendido, anulado. No partial fulfilment; the reservation never expires, voiding the order releases it.
- S4. An order is converted in full into a boleta or factura draft, keeping its prices. The reservation holds until the document is issued, then becomes a real stock exit.
- S5. With "No permitir vender sin stock" on, point of sale, invoicing and manual stock exits check the available quantity, not the physical one; a new reserving order cannot exceed it.
- Assumptions: the setting is captured on each order when created (toggling it does not change existing orders); a quote with a live order cannot also be converted directly; a voided sales document leaves its order as atendido; "nota de venta" in this app is the sale record created by a boleta/factura, so no separate document is added; no printable order.

## Tasks

- T1 · S2 S5 · inline · schema, model, order service, reservation in StockService · done (e5186c6)
- T2 · S3 S4 · inline · conversion, quote → order, invoicing price rules, rejected-document replacement · done (e5186c6)
- T3 · S1 S2 S3 S5 · inline · menu, order screens, setting, point of sale, product list · done

Risk: item 1 (new migration), item 4 (concurrent stock reservation).

## Log

- L1: "atualmente existe , cotizaciones y me pidieron separar ventas y de preventa aunque para mi deb eria ir en venta" + "preventa: Pedidos, Cotizaciones"
- L2 (2026-12-28): "es que apartar o no el stock depende de la empresa y su configuracion asi como cuando se pide separar estock en configuracion"
- L3 (2026-12-28): "dale me parece bien" to: Preventa group with Pedidos and Cotizaciones; order from scratch or from a quote; states pendiente, atendido, anulado; converted in full into comprobante or nota de venta; reservation does not expire.
- L4 (2026-12-28): Evidence: 405 tests pass on SQLite; PedidoTest 16/16 on a throwaway MySQL 8.4. Tests were written after the code (no RED observed). A wider MySQL run of older test classes reported numbering failures, not compared against main. No browser check; the dev database still needs `php artisan migrate`.
- L5 (2026-12-28): Independent verifier found 3 blockers (order conversion crashed from the screen; deleting a corrected draft lost the order; a rejected order could be sold twice). Fixed with regression tests, plus product deletion guard and point-of-sale queries: 409 pass on SQLite. Open advisories: wiping test documents reopens orders; an admin can trim an order's draft before issuing; possible MySQL deadlock (not reproduced). Native review stopped with managed_assets_outdated (needs `gentle-ai sync`).
