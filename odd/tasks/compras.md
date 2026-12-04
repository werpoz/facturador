# Feature: Compras y cuentas por pagar

Objective: add purchases from suppliers that add stock, purchases on credit, supplier payments and pending balance.
Branch: `feat/compras` · Delivery: ask-on-risk · Test runner: PHPUnit via `docker compose run --rm app php artisan test` (no PHP on host).

## Specs

- **S1 Proveedores.** CRUD of suppliers per empresa: tipo/número de documento (RUC, DNI, …), razón social, dirección, teléfono, correo. Unique `(empresa_id, tipo_documento, numero_documento)`.
- **S2 Registrar compra.** Proveedor, tipo de documento del proveedor (factura, boleta, nota de venta / otro), serie y número (unique per empresa + proveedor + tipo), fecha de emisión, forma de pago (contado / crédito), fecha de vencimiento (required when crédito, ≥ emisión), ítems (producto, cantidad, costo unitario, afectación IGV). Totals via `CalculadoraTotales`. A registered purchase is not editable; only voidable (S5).
  - Assumption: unit cost is entered **including IGV**, same as sales prices (`CalculadoraTotales::calcularItem`).
- **S3 Stock.** Registering a purchase adds stock through `StockService::mover()` for products with `controla_stock`, new movement type `Compra`, linked to the purchase (`movimientos_stock.compra_id`). Visible in the Kardex.
- **S4 Contado / crédito.** Contado: registering requires a medio de pago and records one full payment; saldo 0. Crédito: saldo = total, estado `pendiente`.
- **S5 Pagos a proveedor.** Register a payment (fecha, medio `MedioPago`, monto, referencia) on a credit purchase. 0 < monto ≤ saldo. Updates `pagado`/`saldo` and estado: `pendiente` → `parcial` → `pagada`.
- **S6 Anular compra.** Allowed only when the purchase has no payments besides the automatic contado one; reverts the stock it added (fails if that stock was already sold); estado `anulada`, saldo 0. Logged in bitácora.
- **S7 Cuentas por pagar.** Purchases list filterable by proveedor and estado; a "Por pagar" view (saldo > 0) highlighting overdue (vencimiento < hoy); header total por pagar.
- **S8 Permisos.** New `Permiso::VerCompras` (Admin, Contador) and `Permiso::GestionarCompras` (Admin: proveedores, compras, pagos, anular). Vendedor sees nothing. Bitácora on proveedor, compra and pago.
- **S9 Demo y docs.** Seeder adds demo proveedores; README documents the module.

## Tasks

| ID | Specs | Route | Status | Commit |
|---|---|---|---|---|
| T1 | S1, S8 | inline | done (RED: ComponentNotFound → GREEN 133 passed) | see git log |
| T2 | S2, S3, S4, S6, S8 | inline | done (RED 15 failed → GREEN 150 passed) | see git log |
| T3 | S5, S7 | inline | done (RED 8 failed → GREEN 158 passed) | see git log |
| T4 | S9 | inline | done (159 passed) | see git log |

Route evidence: units depend on each other (T2 needs T1's proveedores, T3 needs T2's compras), so no parallel-writer reason; inline.

## Log

- **L1 (2026-12-03, user):** "el sistema se ve bien pro falta compras creo" → chose option "2 por el momeento" = "Básico + cuentas por pagar: lo anterior, más compras a crédito, pagos al proveedor y saldo pendiente", where básico = "registrar la factura del proveedor (RUC, serie-número, fecha, ítems, costo e IGV) y que eso sume stock automáticamente".
- **L2:** Conventions mapped (tenancy via Filament `empresa()`, `Permiso` enum, `StockService::mover()` single stock path, `MedioPago` reusable, BigDecimal money, PHPUnit + DatabaseSeeder). `pagos` is tied to ventas, so supplier payments get their own table `pagos_compra`.
- **L3 (T2):** Decisions: voided purchases free their document number (`vigente` NULL in unique index) so a mistaken registration can be re-entered; credit purchases with payments cannot be voided; contado payment is voided with its purchase. Filament auto-assigns the active tenant on create, so cross-company test data is inserted with `DB::table`. `StockService::mover()` gained a trailing `?Compra $compra` param (existing callers unchanged; full suite green).
- **L4 (verify):** Independent verifier: S1–S9 met, no blockers (159 passed; baseline `main` suite green). Fixed advisories: payment that rounds to 0.00 (e.g. 0.001) now rejected (RED→GREEN); Kardex "Compra" column hidden for users without `VerCompras` (motivo text still names the document). Accepted as product decisions: zero-cost items allowed; tests use fixed dates. Native RDD review: preflight blocked on `intended_untracked_selection_required` (selection JSON schema not exposed by the CLI) → unavailable, not run.
- **L5 (2026-12-03, audit before merging to main):** User: "puedes fusionar todo en main y pasar una auditoria". Fixed: floats from the panel were truncated (33.3 stored as 33), MySQL deadlocks between concurrent purchases (80 purchases → 31), zero-total credit purchase stayed pending forever, delete permissions ignored by Filament, purchased products offered for deletion. Regression tests: `CorreccionesAuditoriaComprasTest`, `PermisosBorradoTest`, concurrency scenario 5.
