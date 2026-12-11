<?php

/*
 | Technical configuration only. Business policies (commission, geofence, review windows, …)
 | live in the Settings engine (app/Modules/Settings), never here (MDP §44, ADR-010).
 */
return [
    'timezone' => 'Asia/Baghdad',
    'currency' => 'IQD',
    'locales' => ['ar', 'en', 'ku'],
    'sms' => [
        'driver' => env('RAFGO_SMS_DRIVER', 'log'),   // log | infobip
        'infobip' => [
            'base_url' => env('RAFGO_INFOBIP_BASE_URL'),        // the account's own https://xxxxx.api.infobip.com
            'api_key' => env('RAFGO_INFOBIP_API_KEY'),
            'sms_sender' => env('RAFGO_INFOBIP_SMS_SENDER'),    // registered sender name; empty uses the trial sender
            'wa_sender' => env('RAFGO_INFOBIP_WA_SENDER'),      // WhatsApp number; empty means SMS only
            'wa_template' => env('RAFGO_INFOBIP_WA_TEMPLATE'),  // approved authentication template name
            'wa_language' => env('RAFGO_INFOBIP_WA_LANGUAGE'),  // template language code, defaults to the user's locale
        ],
    ],
    // Inbox that receives every company verification request, with a one-click approve link (ADR-066).
    // Firebase Cloud Messaging service account JSON, base64 on one line (ADR-067). Empty: pushes are only logged.
    'fcm' => ['credentials_b64' => env('RAFGO_FCM_CREDENTIALS_B64', '')],
    'verification_inbox' => env('RAFGO_VERIFICATION_INBOX', 'rafgoapp@gmail.com'),
    'verification_link_hours' => (int) env('RAFGO_VERIFICATION_LINK_HOURS', 72),
    'otp' => [
        // Hash key for OTP codes; falls back to APP_KEY.
        'pepper' => env('RAFGO_OTP_PEPPER'),
    ],
    // Access token lifetime: web sessions are short, app tokens rotate on each sign-in (ADR-056).
    'auth' => [
        'web_token_hours' => (int) env('RAFGO_WEB_TOKEN_HOURS', 12),
        'app_token_days' => (int) env('RAFGO_APP_TOKEN_DAYS', 90),
        'web_idle_minutes' => (int) env('RAFGO_WEB_IDLE_MINUTES', 480),
        'admin_idle_minutes' => (int) env('RAFGO_ADMIN_IDLE_MINUTES', 15),
    ],
    'hmac_key' => env('RAFGO_HMAC_KEY'), // for ID number hashes; falls back to APP_KEY
    // Live messaging (Pusher protocol, e.g. Laravel Reverb). Empty key/secret → apps poll; channel auth answers 503.
    'realtime' => [
        'key' => env('REVERB_APP_KEY'),
        'secret' => env('REVERB_APP_SECRET'),
        'log' => env('RAFGO_REALTIME_LOG', false),
    ],
];
