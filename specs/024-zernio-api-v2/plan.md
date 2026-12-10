# 024 — Plan

## Files
- `config/zernio.php` — add `api_version`, `v1_base_url`, `v2_base_url`; keep `base_url` as a
  legacy override.
- `app/Services/WhatsApp/ZernioService.php` — version resolver + v2 request shapes.
- `tests/Unit/ZernioApiV2Test.php` — `Http::fake()` contract tests (no DB, no network).

## Design
- `$this->apiVersion` resolved once in the constructor (`v1` | `v2`).
- `resolveBaseUrl()`: if `base_url` still contains `/api/v1` and the version is v2, switch to
  `v2_base_url`; otherwise use what is configured. Keeps `.env` unchanged (R2).
- `headers(?string $idempotencyKey = null)` adds the key header only when one is passed.
- One small `errorMessage(array $data, $response): string` helper for v1 (`error` string) and
  v2 (`error.message`/`error.code`).
- `sendSmart()` unchanged: template first, text fallback.

## Risks
- **Template body shape** is the only real risk: a wrong shape = 400 and the fallback path
  kicks in, so reminders would silently degrade to text (which fails outside 24h).
  Mitigation: a contract test pins the body, plus a supervised live send to the owner's number.
- **Idempotency**: a reused key can replay an old answer, so keys are per-call by default and
  only caller-supplied when the caller knows it is retrying.
- Live verification of writes needs `ZERNIO_MONTHLY_REMINDER_ENABLED=false` and an explicit go
  from the owner (real WABA, real billing).
