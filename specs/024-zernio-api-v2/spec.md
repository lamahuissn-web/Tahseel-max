# 024 — Zernio API v2 Migration

## Why
Zernio released API v2 (2026-12-07). New features ship only in v2; v1 is supported until
**2027-03-07** and keeps working afterwards without support. Doing the move now means we do
it on a quiet day instead of under a deadline.

## Scope (in)
Every Zernio call the app makes. They all live in one class, `App\Services\WhatsApp\ZernioService`:

| # | v1 (today) | v2 |
|---|---|---|
| 1 | `GET {base}/whatsapp/sandbox/sessions` | `GET /channels/whatsapp/sandbox/sessions` |
| 2 | `GET {base}/whatsapp/number-info?accountId=` | `GET /channels/whatsapp/{accountId}` |
| 3 | `GET {base}/inbox/conversations` (cursor loop) | `GET /conversations/search?participant=(+ accountId)` then `GET /conversations` fallback |
| 4 | `POST {base}/inbox/conversations/{id}/messages` | `POST /messages` `{conversationId, message}` |
| 5 | `POST {base}/inbox/conversations` (flat template) | `POST /messages` `{accountId, to, template:{elements:[…]}}` |

## Scope (out)
- Webhook payload handling (`ZernioWebhookController`) — event names/shape unchanged for
  `message.delivered/read/failed`; verified by test only if a real event arrives.
- Queueing, rate limiting, reminder enable/disable logic, template approval.
- No new DB tables, no migrations.

## Requirements
- **R1** Version switch via env only: `ZERNIO_API_VERSION=v1|v2` (default `v2`). Flipping to
  `v1` restores today's behaviour exactly — a one-line rollback.
- **R2** `.env` stays untouched: a legacy `ZERNIO_BASE_URL=https://zernio.com/api/v1` must not
  break v2; the v2 host (`https://api.zernio.com/v2`) is resolved automatically.
- **R3** Every v2 write carries an **`Idempotency-Key`** header (v2 refuses a write without it).
  Callers may pass their own key; otherwise a UUID is generated per call.
- **R4** v2 template body is the Meta send shape:
  `template.elements[0] = {name, language, components:[{type:"body", parameters:[{type:"text", text}]}]}`.
  Flat `templateName/templateLanguage/templateParams/participantId` must NOT be sent to v2
  (`400 unknown_field`).
- **R5** Reads must tolerate both id shapes (`id` in v2, `_id` in v1) and v2 typed errors
  (`error.code` + `error.message`); the existing `['ok','messageId','error']` contract is kept.
- **R6** No silent behaviour change for callers: `status()`, `findConversation()`, `sendText()`,
  `sendTemplate()`, `sendSmart()` keep their signatures and return shapes.

## Acceptance
1. With `ZERNIO_API_VERSION=v2`, a template send issues `POST https://api.zernio.com/v2/messages`
   with an `Idempotency-Key` header and the nested `template.elements` body.
2. With `ZERNIO_API_VERSION=v1`, the exact v1 URLs/bodies of today are used (regression test).
3. Sandbox status and WABA status resolve the v2 paths.
4. Unit tests green; no changes outside `ZernioService`, `config/zernio.php`, tests, spec.
