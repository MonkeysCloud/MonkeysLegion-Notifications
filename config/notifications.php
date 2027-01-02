<?php

declare(strict_types=1);

return [
    // Controls the notifications table name used when publishing migrations.
    'table' => $_ENV['NOTIFICATIONS_TABLE'] ?? 'notifications',

    // Settings of the channels. Mail and database are always on.
    'notifications' => [
        // Also: 'slack', 'teams', 'webhook', 'sms', 'push'
        'channels' => [],

        'sms' => [
            'driver' => $_ENV['SMS_DRIVER'] ?? 'twilio', // twilio or vonage
            'twilio' => [
                'account_sid' => $_ENV['TWILIO_ACCOUNT_SID'] ?? null,
                'auth_token' => $_ENV['TWILIO_AUTH_TOKEN'] ?? null,
                // A number, a sender name, or the ID of a messaging service.
                'from' => $_ENV['TWILIO_FROM'] ?? null,
            ],
            'vonage' => [
                'api_key' => $_ENV['VONAGE_API_KEY'] ?? null,
                'api_secret' => $_ENV['VONAGE_API_SECRET'] ?? null,
                'from' => $_ENV['VONAGE_FROM'] ?? null,
            ],
        ],

        'push' => [
            // The service of device tokens that are plain text: fcm or apns.
            'default' => $_ENV['PUSH_DEFAULT'] ?? 'fcm',
            'fcm' => [
                // The service account file from the Firebase console, or its content.
                'credentials' => $_ENV['FCM_CREDENTIALS'] ?? null,
            ],
            'apns' => [
                'team_id' => $_ENV['APNS_TEAM_ID'] ?? null,
                'key_id' => $_ENV['APNS_KEY_ID'] ?? null,
                'topic' => $_ENV['APNS_TOPIC'] ?? null, // The bundle ID of the app.
                'private_key' => $_ENV['APNS_PRIVATE_KEY'] ?? null, // The .p8 file, or its content.
                'sandbox' => $_ENV['APNS_SANDBOX'] ?? false, // true for apps that Xcode installed.
            ],
        ],
    ],
];
