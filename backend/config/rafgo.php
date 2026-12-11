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
        'driver' => env('RAFGO_SMS_DRIVER', 'log'),
    ],
    'otp' => [
        // Hash key for OTP codes; falls back to APP_KEY.
        'pepper' => env('RAFGO_OTP_PEPPER'),
    ],
    'hmac_key' => env('RAFGO_HMAC_KEY'), // for ID number hashes; falls back to APP_KEY
    // Live messaging (Pusher protocol, e.g. Laravel Reverb). Empty key/secret → apps poll; channel auth answers 503.
    'realtime' => [
        'key' => env('REVERB_APP_KEY'),
        'secret' => env('REVERB_APP_SECRET'),
        'log' => env('RAFGO_REALTIME_LOG', false),
    ],
];
