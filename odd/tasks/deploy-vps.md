# Production deployment on a VPS with Docker

Branch: feat/deploy-vps · Delivery: ask-on-risk · No push · Tests: `docker compose run --rm --no-deps -T app php artisan test`

## Specs
- S1 Production image with a real web server and MySQL 8.4; secrets and local files never enter the image.
- S2 Queue worker and scheduler always running.
- S3 HTTPS, and trusted proxies configurable (untrusted by default).
- S4 Backups of the database and the XML/CDR files, APP_KEY kept apart, with a restore that was actually run.

## Tasks
- [x] T1 · S1-S3 · inline
- [x] T2 · S4 · inline

## Log
- L1: "que falta para prod" → "en un vps , con docker" (answers where to host items 1-4).
- 2026-12-28: Engram mirror pending (memory writes were rejected by the auto-mode check).
- 2026-12-28: T1 4a2d1ff, T2 36dcd69. Evidence: 389 tests pass, pint passes; HTTPS, queue, scheduler and restore onto an empty stack run locally.
- 2026-12-28: verifier found 2 blockers (local files entering the image; reverse proxy guide without Host). Fixed and reproduced as resolved. Commit: fix(deploy).
- Not tested: real VPS, ACME certificate, real SMTP and PSE, amd64 build, Linux cron.
- Risk: item 5 (deploy), item 2 (trusted proxies).
