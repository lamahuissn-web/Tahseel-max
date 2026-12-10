<?php

/**
 * Zernio WhatsApp transport configuration.
 *
 * Driver switch: 'openwa' (default, production) or 'zernio' (test/production).
 * Set WHATSAPP_DRIVER=zernio in .env to activate Zernio transport.
 */
return [
    'driver' => env('WHATSAPP_DRIVER', 'openwa'),

    // Zernio API settings
    //
    // API version switch (spec 024): 'v2' (default) or 'v1'.
    // v1 is supported until 2027-03-07 and keeps working after that without support.
    // Flipping this back to 'v1' restores the old host and request shapes exactly.
    'api_version' => env('ZERNIO_API_VERSION', 'v2'),

    // Legacy single knob. If it still points at the v1 host while api_version=v2,
    // the service upgrades it to v2_base_url automatically (no .env edit needed).
    'base_url' => env('ZERNIO_BASE_URL', 'https://api.zernio.com/v2'),

    'v1_base_url' => env('ZERNIO_V1_BASE_URL', 'https://zernio.com/api/v1'),
    'v2_base_url' => env('ZERNIO_V2_BASE_URL', 'https://api.zernio.com/v2'),

    'api_key' => env('ZERNIO_API_KEY', ''),
    'account_id' => env('ZERNIO_ACCOUNT_ID', ''),

    // WhatsApp Business Account ID (from Zernio dashboard)
    'waba_id' => env('ZERNIO_WABA_ID', ''),

    // Sandbox mode: uses /whatsapp/sandbox/* endpoints (free, 50 msgs/day)
    // Set to false for real WABA production sending
    'sandbox' => env('ZERNIO_SANDBOX', true),

    // Webhook secret for X-Zernio-Signature verification (set in dashboard)
    'webhook_secret' => env('ZERNIO_WEBHOOK_SECRET', ''),

    // Template names (Meta-approved, set after approval)
    'receipt_template' => env('ZERNIO_RECEIPT_TEMPLATE', 'payment_receipt_v4'),
    'reminder_template' => env('ZERNIO_REMINDER_TEMPLATE', ''),

    // Manual-only kill switch for monthly reminders.
    // Monthly reminders are DESIGNED to be manual (you click Send). This flag is a
    // defensive FAIL-CLOSED guard: MonthlyReminderNotifier refuses to enqueue anything
    // unless ZERNIO_MONTHLY_REMINDER_ENABLED=true. It can never auto-fire, and even
    // manual sends require this to be explicitly on.
    'monthly_reminder_enabled' => env('ZERNIO_MONTHLY_REMINDER_ENABLED', false),
];
