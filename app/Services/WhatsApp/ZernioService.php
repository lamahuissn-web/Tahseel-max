<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Zernio WhatsApp adapter — supports both sandbox and real WABA, on API v1 or v2.
 *
 * The version is chosen by config only (`ZERNIO_API_VERSION=v1|v2`, default v2), so a
 * rollback is a one-line env change:
 *  - v1: https://zernio.com/api/v1
 *        /whatsapp/sandbox/sessions · /whatsapp/number-info
 *        /inbox/conversations · /inbox/conversations/{id}/messages
 *  - v2: https://api.zernio.com/v2
 *        /channels/whatsapp/sandbox/sessions · /channels/whatsapp/{accountId}
 *        /conversations (+ /conversations/search) · /messages
 *
 * Differences that matter (spec 024):
 *  - v2 refuses a write without an `Idempotency-Key` header.
 *  - v2 wants the nested Meta template shape (`template.elements[]`); the flat v1
 *    fields are a hard 400 (`unknown_field`).
 *  - v2 renders ids as `id` (v1 used `_id`) and errors as `error.{code,message}`.
 *
 * Key WhatsApp rules (unchanged by the version):
 *  - Free-form text ONLY within 24h of the customer's last message
 *  - Outside 24h window: Meta-approved template REQUIRED
 *  - Templates billed by Meta directly to your WABA payment method
 */
class ZernioService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $accountId;
    protected string $wabaId;
    protected bool $sandbox;

    /** 'v1' or 'v2' */
    protected string $apiVersion;

    public function __construct()
    {
        $this->apiVersion = strtolower((string) config('zernio.api_version', 'v2')) === 'v1' ? 'v1' : 'v2';
        $this->baseUrl = $this->resolveBaseUrl();
        $this->apiKey = (string) config('zernio.api_key');
        $this->accountId = (string) config('zernio.account_id');
        $this->wabaId = (string) config('zernio.waba_id');
        $this->sandbox = (bool) config('zernio.sandbox', true);
    }

    /**
     * Pick the host for the selected version.
     *
     * A legacy `ZERNIO_BASE_URL=https://zernio.com/api/v1` left in .env must not send
     * v2 paths to the v1 host, so it is upgraded here instead of forcing an .env edit
     * on every version switch (spec 024 R2).
     */
    protected function resolveBaseUrl(): string
    {
        $configured = rtrim((string) config('zernio.base_url'), '/');

        if ($this->apiVersion === 'v2' && ($configured === '' || str_contains($configured, '/api/v1'))) {
            $configured = rtrim((string) config('zernio.v2_base_url', 'https://api.zernio.com/v2'), '/');
        }

        if ($configured === '') {
            $configured = rtrim((string) config('zernio.v1_base_url', 'https://zernio.com/api/v1'), '/');
        }

        return $configured;
    }

    protected function isV2(): bool
    {
        return $this->apiVersion === 'v2';
    }

    protected function headers(?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    /**
     * Check WhatsApp connection status.
     *
     * Sandbox: GET /whatsapp/sandbox/sessions · v2 GET /channels/whatsapp/sandbox/sessions
     * Real WABA: GET /whatsapp/number-info?accountId= · v2 GET /channels/whatsapp/{accountId}
     */
    public function status(): array
    {
        try {
            if ($this->sandbox) {
                return $this->sandboxStatus();
            }

            return $this->wabaStatus();
        } catch (\Exception $e) {
            Log::error('Zernio status check failed: '.$e->getMessage());

            return ['ok' => false, 'reachable' => false, 'error' => $e->getMessage()];
        }
    }

    protected function sandboxStatus(): array
    {
        $path = $this->isV2() ? '/channels/whatsapp/sandbox/sessions' : '/whatsapp/sandbox/sessions';

        $response = Http::withHeaders($this->headers())
            ->timeout(10)
            ->get($this->baseUrl.$path);

        if (! $response->successful()) {
            return ['ok' => false, 'reachable' => true, 'error' => $this->errorMessage($response, (array) $response->json())];
        }

        $data = (array) $response->json();
        $session = $data['sessions'][0] ?? $data['data'][0] ?? null;

        return [
            'ok' => is_array($session) && ($session['status'] ?? null) === 'active',
            'reachable' => true,
            'sandboxNumber' => $data['sandboxNumber'] ?? ($data['sandbox']['number'] ?? null),
            'session' => $session,
        ];
    }

    protected function wabaStatus(): array
    {
        if ($this->isV2()) {
            $response = Http::withHeaders($this->headers())
                ->timeout(10)
                ->get($this->baseUrl.'/channels/whatsapp/'.rawurlencode($this->accountId));
        } else {
            $response = Http::withHeaders($this->headers())
                ->timeout(10)
                ->get($this->baseUrl.'/whatsapp/number-info', [
                    'accountId' => $this->accountId,
                ]);
        }

        if (! $response->successful()) {
            return ['ok' => false, 'reachable' => true, 'error' => $this->errorMessage($response, (array) $response->json())];
        }

        $data = (array) $response->json();
        $phone = $data['phone'] ?? [];
        $waba = $data['waba'] ?? [];

        $connected = ($phone['status'] ?? '') === 'CONNECTED';

        return [
            'ok' => $connected,
            'reachable' => true,
            'wabaId' => $waba['id'] ?? $this->wabaId,
            // v2 returns camelCase (`displayPhoneNumber`), v1 snake_case.
            'phone' => $phone['displayPhoneNumber'] ?? $phone['display_phone_number'] ?? null,
            'status' => $phone['status'] ?? 'unknown',
            'waba' => $waba,
        ];
    }

    /**
     * Find the inbox conversation id for a phone (digits-only E.164 compare).
     * Used for free-form text within the 24h customer-service window.
     *
     * v2 answers this in one call (`GET /conversations/search`) and only falls back to
     * paging the whole inbox when the search yields nothing usable.
     */
    public function findConversation(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        if ($digits === '') {
            return null;
        }

        if ($this->isV2()) {
            $found = $this->searchConversationV2($digits);

            if ($found !== null) {
                return $found;
            }

            return $this->scanConversations($digits, $this->baseUrl.'/conversations');
        }

        return $this->scanConversations($digits, $this->baseUrl.'/inbox/conversations');
    }

    protected function searchConversationV2(string $digits): ?string
    {
        // The search answer is cursor-paged too: an empty first page can still carry
        // `pagination.hasMore`. Follow a bounded number of pages before giving up and
        // letting the caller scan the inbox.
        $cursor = null;
        $pages = 0;

        do {
            try {
                // Zernio only matches digits here: a leading '+' returns zero hits
                // (verified live), which would waste the search and fall back to a full scan.
                $query = ['participant' => $digits, 'limit' => 25];

                if ($this->accountId !== '') {
                    $query['accountId'] = $this->accountId;
                }

                if ($cursor) {
                    $query['cursor'] = $cursor;
                }

                $response = Http::withHeaders($this->headers())
                    ->timeout(10)
                    ->get($this->baseUrl.'/conversations/search', $query);

                if (! $response->successful()) {
                    return null;
                }

                $data = (array) $response->json();

                foreach ((array) ($data['data'] ?? []) as $conversation) {
                    $participant = $this->participantDigits($conversation);

                    if ($participant === $digits || $participant === '') {
                        $id = $conversation['id'] ?? $conversation['_id'] ?? null;

                        if ($id) {
                            return (string) $id;
                        }
                    }
                }

                $cursor = ($data['pagination']['hasMore'] ?? false)
                    ? ($data['pagination']['nextCursor'] ?? null)
                    : null;
            } catch (\Exception $e) {
                Log::warning('Zernio conversation search failed: '.$e->getMessage());

                return null;
            }

            $pages++;
        } while ($cursor && $pages < 3);

        return null;
    }

    /**
     * Cursor walk over a conversations list (shared by both versions).
     */
    protected function scanConversations(string $digits, string $url): ?string
    {
        $cursor = null;

        do {
            // v2 accepts `limit`; v1 did not (its list took only `cursor`), so the
            // v1 request stays byte-identical to the pre-migration code.
            $query = $this->isV2() ? ['limit' => 50] : [];

            if ($cursor) {
                $query['cursor'] = $cursor;
            }

            $response = Http::withHeaders($this->headers())->timeout(10)->get($url, $query);

            if (! $response->successful()) {
                return null;
            }

            $data = (array) $response->json();

            foreach ((array) ($data['data'] ?? []) as $conversation) {
                if ($this->participantDigits($conversation) === $digits) {
                    $id = $conversation['id'] ?? $conversation['_id'] ?? null;

                    if ($id) {
                        return (string) $id;
                    }
                }
            }

            $cursor = $data['pagination']['nextCursor'] ?? null;
        } while ($cursor);

        return null;
    }

    /**
     * Digits of a conversation's participant, tolerating both API shapes.
     */
    protected function participantDigits($conversation): string
    {
        $raw = $conversation['participantId']
            ?? ($conversation['participant']['id'] ?? null)
            ?? ($conversation['participant']['phone'] ?? null)
            ?? ($conversation['contact']['phone'] ?? null)
            ?? '';

        return (string) preg_replace('/\D+/', '', (string) $raw);
    }

    /**
     * Send free-form text inside the 24h customer-service window.
     *
     * Works when the customer has messaged us within the last 24 hours.
     * Outside this window, use sendTemplate() instead.
     *
     * v1: POST /inbox/conversations/{conversationId}/messages  {accountId, message}
     * v2: POST /messages                                       {conversationId, message}
     *
     * @return array{ok: bool, messageId: ?string, error: ?string}
     */
    public function sendText(string $phone, string $message, ?string $idempotencyKey = null): array
    {
        $conversationId = $this->findConversation($phone);

        if (! $conversationId) {
            return [
                'ok' => false,
                'messageId' => null,
                'error' => 'No open 24h window/conversation for '.$phone
                    .' — a Meta-approved template is required to open one.',
            ];
        }

        try {
            if ($this->isV2()) {
                $response = Http::withHeaders($this->headers($idempotencyKey ?? (string) Str::uuid()))
                    ->timeout(20)
                    ->post($this->baseUrl.'/messages', [
                        'conversationId' => $conversationId,
                        'message' => $message,
                    ]);
            } else {
                $response = Http::withHeaders($this->headers())
                    ->timeout(20)
                    ->post($this->baseUrl.'/inbox/conversations/'.$conversationId.'/messages', [
                        'accountId' => $this->accountId,
                        'message' => $message,
                    ]);
            }

            $data = (array) $response->json();

            if (! $response->successful()) {
                return ['ok' => false, 'messageId' => null, 'error' => $this->errorMessage($response, $data)];
            }

            return ['ok' => true, 'messageId' => $this->extractMessageId($data), 'error' => null];
        } catch (\Exception $e) {
            Log::error('Zernio sendText failed: '.$e->getMessage());

            return ['ok' => false, 'messageId' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Send a Meta-approved WhatsApp template message.
     *
     * v1: POST /inbox/conversations with flat templateName/templateLanguage/templateParams.
     * v2: POST /messages with the nested Meta shape:
     *     template.elements[0] = {name, language, components:[{type:"body", parameters:[…]}]}
     *     (the flat fields are rejected by v2 as 400 unknown_field).
     *
     * @param  string  $phone  E.164 phone number (e.g. "+961****1562")
     * @param  string  $templateName  Meta-approved template name (e.g. "payment_receipt")
     * @param  string  $language  Template language code (e.g. "ar", "en_US")
     * @param  array  $variables  Template body variables in order (e.g. ["10", "2026-08-17"])
     * @return array{ok: bool, messageId: ?string, error: ?string}
     */
    public function sendTemplate(string $phone, string $templateName, string $language = 'ar', array $variables = [], ?string $idempotencyKey = null): array
    {
        if ($this->sandbox) {
            return [
                'ok' => false,
                'messageId' => null,
                'error' => 'Template sending requires real WABA mode (ZERNIO_SANDBOX=false)',
            ];
        }

        if (empty($this->wabaId)) {
            return [
                'ok' => false,
                'messageId' => null,
                'error' => 'ZERNIO_WABA_ID not configured',
            ];
        }

        $digits = (string) preg_replace('/\D+/', '', $phone);

        try {
            if ($this->isV2()) {
                $element = [
                    'name' => $templateName,
                    'language' => $language,
                ];

                if ($variables !== []) {
                    $element['components'] = [[
                        'type' => 'body',
                        'parameters' => array_map(
                            fn ($v) => ['type' => 'text', 'text' => (string) $v],
                            array_values($variables)
                        ),
                    ]];
                }

                $response = Http::withHeaders($this->headers($idempotencyKey ?? (string) Str::uuid()))
                    ->timeout(20)
                    ->post($this->baseUrl.'/messages', [
                        'accountId' => $this->accountId,
                        'to' => '+'.$digits,
                        'template' => ['elements' => [$element]],
                    ]);
            } else {
                $response = Http::withHeaders($this->headers())
                    ->timeout(20)
                    ->post($this->baseUrl.'/inbox/conversations', [
                        'accountId' => $this->accountId,
                        'participantId' => $digits,
                        'templateName' => $templateName,
                        'templateLanguage' => $language,
                        'templateParams' => array_map(fn ($v) => (string) $v, $variables),
                    ]);
            }

            $data = (array) $response->json();

            if (! $response->successful()) {
                $error = $this->errorMessage($response, $data);

                Log::warning('Zernio template send failed', [
                    'phone' => substr($phone, 0, 6).'***',
                    'template' => $templateName,
                    'status' => $response->status(),
                    'api' => $this->apiVersion,
                    'error' => $error,
                ]);

                return ['ok' => false, 'messageId' => null, 'error' => $error];
            }

            return ['ok' => true, 'messageId' => $this->extractMessageId($data), 'error' => null];
        } catch (\Exception $e) {
            Log::error('Zernio template send failed: '.$e->getMessage());

            return ['ok' => false, 'messageId' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Auto-detect whether to send free-form text or template based on 24h window.
     *
     * If template variables are provided, ALWAYS prefer the template
     * (receipts/reminders are business-initiated — template is the only
     * compliant path outside the 24h window). Free-form text is only used
     * when no template is available (e.g. manual replies within 24h window).
     *
     * @return array{ok: bool, messageId: ?string, method: string, error: ?string}
     */
    public function sendSmart(string $phone, string $message, ?string $templateName = null, string $language = 'ar', array $variables = [], ?string $idempotencyKey = null): array
    {
        // Template takes priority when provided (business-initiated: receipts, reminders)
        if ($templateName && ! $this->sandbox) {
            $templateResult = $this->sendTemplate(
                $phone,
                $templateName,
                $language,
                $variables,
                $idempotencyKey ? $idempotencyKey.'-tpl' : null
            );

            if ($templateResult['ok']) {
                return [...$templateResult, 'method' => 'template'];
            }

            Log::warning('Zernio template send failed — falling back to text', [
                'phone' => substr($phone, 0, 6).'***',
                'template' => $templateName,
                'error' => $templateResult['error'] ?? 'unknown',
            ]);
        }

        // No template available or template failed — try free-form text (within 24h window)
        $result = $this->sendText(
            $phone,
            $message,
            $idempotencyKey ? $idempotencyKey.'-txt' : null
        );

        if ($result['ok']) {
            return [...$result, 'method' => 'text'];
        }

        // Both failed
        $templateError = ($templateName && ! $this->sandbox)
            ? ' | Template failed: '.($templateResult['error'] ?? 'unknown')
            : '';

        return [
            'ok' => false,
            'messageId' => null,
            'method' => 'none',
            'error' => $result['error'].$templateError,
        ];
    }

    /**
     * Normalise the message id across both versions.
     */
    protected function extractMessageId(array $data): ?string
    {
        $candidates = [
            $data['data']['id'] ?? null,
            $data['data']['messageId'] ?? null,
            $data['data']['message_id'] ?? null,
            $data['id'] ?? null,
            $data['messageId'] ?? null,
            $data['messages'][0]['id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }

            if (is_int($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * One error string for v1 (`error` string) and v2 (`error.{code,message}`).
     */
    protected function errorMessage($response, array $data = []): string
    {
        $error = $data['error'] ?? null;

        if (is_array($error)) {
            $parts = array_filter([
                $error['code'] ?? null,
                $error['message'] ?? null,
            ], fn ($v) => is_string($v) && $v !== '');

            if ($parts !== []) {
                return implode(': ', $parts);
            }

            $encoded = json_encode($error, JSON_UNESCAPED_UNICODE);

            return $encoded !== false ? $encoded : 'unknown error';
        }

        if (is_string($error) && $error !== '') {
            return $error;
        }

        if (! empty($data['message']) && is_string($data['message'])) {
            return $data['message'];
        }

        return (string) $response->body();
    }
}
