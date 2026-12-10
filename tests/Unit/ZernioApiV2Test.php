<?php

namespace Tests\Unit;

use App\Services\WhatsApp\ZernioService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Contract tests for the Zernio API v2 migration (spec 024).
 *
 * No network and no database: every call is faked, and the assertions pin the exact
 * URL, headers and body each version must produce. The v1 cases exist so the rollback
 * switch (`ZERNIO_API_VERSION=v1`) is proven to still speak v1 byte-for-byte.
 */
class ZernioApiV2Test extends TestCase
{
    protected function zernioConfig(array $overrides = []): void
    {
        config(array_merge([
            'zernio.driver' => 'zernio',
            'zernio.api_version' => 'v2',
            // Deliberately left on the legacy v1 host: the service must upgrade it.
            'zernio.base_url' => 'https://zernio.com/api/v1',
            'zernio.v1_base_url' => 'https://zernio.com/api/v1',
            'zernio.v2_base_url' => 'https://api.zernio.com/v2',
            'zernio.api_key' => 'test-key',
            'zernio.account_id' => 'acc-123',
            'zernio.waba_id' => 'waba-456',
            'zernio.sandbox' => false,
        ], $overrides));
    }

    private function fakeZernio(array $messages = ['data' => ['id' => 'msg_v2_1']]): void
    {
        Http::fake(function (Request $request) use ($messages) {
            $url = $request->url();

            // Every write (v1 and v2) answers with the send payload.
            if ($request->method() === 'POST') {
                return Http::response($messages, 200);
            }

            if (str_contains($url, '/conversations/search')) {
                return Http::response([
                    'data' => [
                        ['id' => 'conv_1', 'participantId' => '96170000001'],
                    ],
                    'pagination' => ['hasMore' => false, 'nextCursor' => null],
                ], 200);
            }

            if (str_contains($url, '/conversations')) {
                return Http::response([
                    'data' => [
                        ['id' => 'conv_1', 'participantId' => '96170000001'],
                    ],
                    'pagination' => ['hasMore' => false, 'nextCursor' => null],
                ], 200);
            }

            if (str_contains($url, '/channels/whatsapp/sandbox/sessions')) {
                return Http::response([
                    'sessions' => [['id' => 'sess_1', 'status' => 'active']],
                    'sandboxNumber' => '+15550001111',
                ], 200);
            }

            if (str_contains($url, '/channels/whatsapp/')) {
                return Http::response([
                    'phone' => ['status' => 'CONNECTED', 'display_phone_number' => '+96170000000'],
                    'waba' => ['id' => 'waba-456', 'name' => 'MegaNet'],
                ], 200);
            }

            if (str_contains($url, '/whatsapp/number-info')) {
                return Http::response([
                    'phone' => ['status' => 'CONNECTED', 'display_phone_number' => '+96170000000'],
                    'waba' => ['id' => 'waba-456'],
                ], 200);
            }

            if (str_contains($url, '/whatsapp/sandbox/sessions')) {
                return Http::response(['sessions' => [['status' => 'active']]], 200);
            }

            // Sends
            return Http::response($messages, 200);
        });
    }

    // ---------------------------------------------------------------- v2

    public function test_v2_template_send_uses_messages_endpoint_with_nested_template_and_idempotency_key(): void
    {
        $this->zernioConfig();
        $this->fakeZernio();

        $result = (new ZernioService())->sendTemplate('+96170000001', 'payment_receipt_v4', 'ar', ['15.00', '2026-11-04']);

        $this->assertTrue($result['ok'], 'template send should succeed');
        $this->assertSame('msg_v2_1', $result['messageId']);

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/v2/messages')) {
                return false;
            }

            $body = $request->data();

            return
                $request->url() === 'https://api.zernio.com/v2/messages'
                && $request->hasHeader('Idempotency-Key')
                && $request->header('Idempotency-Key')[0] !== ''
                && $body['accountId'] === 'acc-123'
                && $body['to'] === '+96170000001'
                && $body['template']['elements'][0]['name'] === 'payment_receipt_v4'
                && $body['template']['elements'][0]['language'] === 'ar'
                && $body['template']['elements'][0]['components'][0]['type'] === 'body'
                && $body['template']['elements'][0]['components'][0]['parameters'] === [
                    ['type' => 'text', 'text' => '15.00'],
                    ['type' => 'text', 'text' => '2026-11-04'],
                ]
                // the flat v1 fields must never reach v2
                && ! array_key_exists('templateName', $body)
                && ! array_key_exists('participantId', $body);
        });
    }

    public function test_v2_text_send_finds_the_conversation_with_one_search_call_then_posts_to_messages(): void
    {
        $this->zernioConfig();
        $this->fakeZernio(['data' => ['id' => 'msg_text_1']]);

        $result = (new ZernioService())->sendText('+96170000001', 'مرحبا');

        $this->assertTrue($result['ok']);
        $this->assertSame('msg_text_1', $result['messageId']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v2/conversations/search')
            // digits only: a leading '+' returns zero hits on the live API
            && str_contains($r->url(), 'participant=96170000001'));

        Http::assertSent(function (Request $r) {
            $body = $r->data();

            return $r->url() === 'https://api.zernio.com/v2/messages'
                && $r->hasHeader('Idempotency-Key')
                && $body === ['conversationId' => 'conv_1', 'message' => 'مرحبا'];
        });

        // v1's inbox list endpoint must not be touched in v2 mode
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/inbox/conversations'));
    }

    public function test_v2_sandbox_status_hits_the_channels_path(): void
    {
        $this->zernioConfig(['zernio.sandbox' => true]);
        $this->fakeZernio();

        $status = (new ZernioService())->status();

        $this->assertTrue($status['ok']);
        $this->assertSame('+15550001111', $status['sandboxNumber']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.zernio.com/v2/channels/whatsapp/sandbox/sessions');
    }

    public function test_v2_waba_status_hits_the_account_snapshot_path(): void
    {
        $this->zernioConfig();
        $this->fakeZernio();

        $status = (new ZernioService())->status();

        $this->assertTrue($status['ok']);
        $this->assertSame('+96170000000', $status['phone']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.zernio.com/v2/channels/whatsapp/acc-123');
    }

    public function test_v2_typed_error_is_surfaced_as_readable_text(): void
    {
        $this->zernioConfig();
        Http::fake([
            'https://api.zernio.com/v2/*' => Http::response([
                'error' => [
                    'code' => 'template_required',
                    'type' => 'invalid_request_error',
                    'message' => 'A number with no conversation yet needs template or category.',
                ],
            ], 400),
        ]);

        $result = (new ZernioService())->sendTemplate('+96170000001', 'payment_receipt_v4', 'ar', ['1']);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('template_required', $result['error']);
        $this->assertStringContainsString('needs template or category', $result['error']);
    }

    // ---------------------------------------------------------------- v1 rollback

    public function test_v1_mode_restores_the_flat_inbox_conversations_payload(): void
    {
        $this->zernioConfig(['zernio.api_version' => 'v1']);
        $this->fakeZernio(['data' => ['messageId' => 'msg_v1_1']]);

        $result = (new ZernioService())->sendTemplate('+96170000001', 'payment_receipt_v4', 'ar', ['15.00']);

        $this->assertTrue($result['ok']);
        $this->assertSame('msg_v1_1', $result['messageId']);

        Http::assertSent(function (Request $r) {
            $body = $r->data();

            return $r->url() === 'https://zernio.com/api/v1/inbox/conversations'
                && $body === [
                    'accountId' => 'acc-123',
                    'participantId' => '96170000001',
                    'templateName' => 'payment_receipt_v4',
                    'templateLanguage' => 'ar',
                    'templateParams' => ['15.00'],
                ]
                // v1 never sends an idempotency key
                && ! $r->hasHeader('Idempotency-Key');
        });
    }

    public function test_v1_mode_still_pages_the_inbox_list_instead_of_searching(): void
    {
        $this->zernioConfig(['zernio.api_version' => 'v1']);
        $this->fakeZernio(['data' => ['messageId' => 'msg_v1_2']]);

        $result = (new ZernioService())->sendText('+96170000001', 'مرحبا');

        $this->assertTrue($result['ok']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/v1/inbox/conversations'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/conversations/search'));
    }

    public function test_v1_sandbox_and_waba_status_keep_their_old_paths(): void
    {
        $this->zernioConfig(['zernio.api_version' => 'v1', 'zernio.sandbox' => true]);
        $this->fakeZernio();
        (new ZernioService())->status();

        $this->zernioConfig(['zernio.api_version' => 'v1', 'zernio.sandbox' => false]);
        (new ZernioService())->status();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://zernio.com/api/v1/whatsapp/sandbox/sessions');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://zernio.com/api/v1/whatsapp/number-info'));
    }

    /**
     * The legacy .env knob is the trap: a v1 host left in place must not receive v2 paths.
     */
    public function test_a_legacy_v1_base_url_in_env_is_upgraded_for_v2(): void
    {
        $this->zernioConfig(['zernio.base_url' => 'https://zernio.com/api/v1/']);
        $this->fakeZernio();

        (new ZernioService())->status();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.zernio.com/v2/'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/api/v1/'));
    }
}
