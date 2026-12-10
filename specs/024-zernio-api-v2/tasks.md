# 024 — Tasks

- [x] T1 config: `api_version`, `v1_base_url`, `v2_base_url`
- [x] T2 service: version resolver + `resolveBaseUrl()`
- [x] T3 status(): v2 sandbox + WABA paths
- [x] T4 findConversation(): v2 `search` first, `list` fallback
- [x] T5 sendText(): v2 `POST /messages` + Idempotency-Key
- [x] T6 sendTemplate(): v2 nested `template.elements` + Idempotency-Key
- [x] T7 error/id normalisation for both versions
- [x] T8 tests: v2 contracts (5 calls) + v1 regression + idempotency header
- [x] T9 focused suites green (27/27) · v1-only suites pinned to `api_version=v1`
- [x] T10a live **read** check on v2: status ok (WABA connected), findConversation found
      the conversation in 0.53s (11s before the digits-only fix)
- [x] T10b live **write** check: one real receipt through v2 — delivered, confirmed back
      through `GET /v2/conversations/{id}/messages` (no identifiers recorded here)
      `GET /v2/conversations/{id}/messages`