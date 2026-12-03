# Feature: Integración real con el PSE Gior Technology

Objective: replace the placeholder `GiorProvider` with Gior's documented API (auth with per-company user/password, sign → send → status), then add comunicación de baja.
Branch: `feat/gior-pse` (stacked on `feat/compras` so the running local app keeps purchases) · Delivery: ask-on-risk · Tests: `docker compose run --rm -T app php artisan test`.
Source of truth: https://github.com/giorsac/Gior-Technology-Services (`Documentation/Integration/Pse/Cpe/*`).

## Specs

- **S1 Credenciales por empresa.** User: "las claves no son .env si no que cada cuenta tiene su user y pass del proorvdor gior". Each empresa stores Gior `usuario` and `contraseña` (encrypted, hidden, never shown in bitácora) instead of the single `pse_token`. Entorno `demo` / `produccion`.
- **S2 Token.** `POST {base}/api/auth/token` with `{"username","password"}` → `access_token` (JWT, `expires_in` 120 s). Sent as `Authorization: Bearer`. Reused while valid (cache per empresa + entorno, renewed before 2 min); a 401 invalidates it.
- **S3 URLs.** Demo `https://demo-api.sendfact.com`, producción `https://api.sendfact.com` (config, overridable).
- **S4 Probar conexión.** In "Datos de la empresa", a button that requests a token and reports OK / the Gior error message.
- **S5 Emitir.** `POST /api/cpe/sign` then `POST /api/cpe/send` with `file_name` (`RUC-TT-SERIE-NUMERO`) and base64 `file_content`. 200 = aceptado (observado if `observations` not empty; keep `xml`, `cdr`); 400 with `is_rejected: true` = rechazado (definitive); anything else = error, retry with the same number. Use `GET /api/cpe/{file_name}/status` to resolve unknown outcomes (e.g. 1033).
- **S6 Formato JSON Gior.** Map the neutral payload (`PayloadBuilder`) to Gior's JSON for factura, boleta, nota de crédito, nota de débito (per `Examples/`).
- **S7 Comunicación de baja (facturas).** Later task, after S1–S6 are validated against demo.

## Tasks

| ID | Specs | Route | Status | Commit |
|---|---|---|---|---|
| T1 | S1, S2, S3, S4 | inline | done (RED 9 failed → GREEN 169 passed) | see git log |
| T2 | S5 | inline | pending | |
| T3 | S6 | inline | pending | |
| T4 | S7 | inline | pending | |

## Log

- **L1 (2026-12-03, user):** "si pero antes necesitas ya sabes configurar el proovedor" · "no estas configurando coreectamerne el user y pass que pide gior" · "comitea y continua porfavor , lo que necesito es ver los cambios en local para darte el punto bueno las claves no son .env si no que cada cuenta tiene su user y pass del proorvdor gior".
- **L2:** Current state verified: only `empresas.pse_token` (encrypted) + `pse_entorno` beta|produccion; `GiorProvider` uses placeholder URLs/format (`config/facturacion.php` TODO). Tests in Auditoria/Flujos/Controles/Stock/PanelFlujos use the placeholder format and will change with T2.
