<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SMS Configuration
    |--------------------------------------------------------------------------
    */

    'sms' => [
        'default' => env('DELIVRA_SMS_DRIVER', 'null'),
        'credits' => env('DELIVRA_SMS_CREDITS', true),
        'drivers' => [
            'null'     => [],
            'unifonic' => [
                'app_sid'  => env('DELIVRA_SMS_UNIFONIC_APP_SID', ''),
                'username' => env('DELIVRA_SMS_UNIFONIC_USERNAME', ''),
                'password' => env('DELIVRA_SMS_UNIFONIC_PASSWORD', ''),
                'sender'   => env('DELIVRA_SMS_UNIFONIC_SENDER', ''),
            ],
            'msegat' => [
                'username' => env('DELIVRA_SMS_MSEGAT_USERNAME', ''),
                'key'      => env('DELIVRA_SMS_MSEGAT_KEY', ''),
                'sender'   => env('DELIVRA_SMS_MSEGAT_SENDER', ''),
            ],
            'yamamah' => [
                'username' => env('DELIVRA_SMS_YAMAMAH_USERNAME', ''),
                'password' => env('DELIVRA_SMS_YAMAMAH_PASSWORD', ''),
                'sender'   => env('DELIVRA_SMS_YAMAMAH_SENDER', ''),
            ],
            'shamelsms' => [
                'username' => env('DELIVRA_SMS_SHAMELSMS_USERNAME', ''),
                'password' => env('DELIVRA_SMS_SHAMELSMS_PASSWORD', ''),
                'sender'   => env('DELIVRA_SMS_SHAMELSMS_SENDER', ''),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Telegram Configuration
    |--------------------------------------------------------------------------
    */

    'telegram' => [
        'default_token'   => env('DELIVRA_TELEGRAM_TOKEN'),
        'default_chat_id' => env('DELIVRA_TELEGRAM_CHAT_ID'),
        'parse_mode'      => env('DELIVRA_TELEGRAM_PARSE_MODE', 'html'),

        // Inbound updates for the default bot. Fires TelegramUpdateReceived.
        'webhook' => [
            'enabled'      => env('DELIVRA_TELEGRAM_WEBHOOK', false),
            'path'         => env('DELIVRA_TELEGRAM_WEBHOOK_PATH', 'delivra/telegram/webhook'),
            'secret_token' => env('DELIVRA_TELEGRAM_WEBHOOK_SECRET'),
            'middleware'   => [],

            // Seconds to remember processed update ids (Telegram resends until it gets a 200).
            'deduplicate_for' => 86400,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Configuration (Meta Cloud API)
    |--------------------------------------------------------------------------
    |
    | Each account is one WhatsApp Business Account (WABA) with its own token
    | and any number of phone numbers (name => phone_number_id).
    */

    'whatsapp' => [
        'default'       => env('DELIVRA_WHATSAPP_ACCOUNT', 'default'),
        'graph_url'     => env('DELIVRA_WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('DELIVRA_WHATSAPP_GRAPH_VERSION', 'v24.0'),

        // Prefix for local numbers starting with 0, e.g. "966" turns 0501234567 into 966501234567.
        'default_country_code' => env('DELIVRA_WHATSAPP_COUNTRY_CODE'),

        'default_language' => env('DELIVRA_WHATSAPP_LANGUAGE', 'en_US'),

        'accounts' => [
            'default' => [
                'token'               => env('DELIVRA_WHATSAPP_TOKEN'),
                'business_account_id' => env('DELIVRA_WHATSAPP_BUSINESS_ACCOUNT_ID'),
                'app_secret'          => env('DELIVRA_WHATSAPP_APP_SECRET'),
                'default_number'      => 'main',
                'numbers'             => [
                    'main' => env('DELIVRA_WHATSAPP_PHONE_NUMBER_ID'),
                ],
            ],
        ],

        /*
        | Template aliases. Code uses the alias, the env picks the real Meta name.
        |
        | 'order_ready' => [
        |     'name'     => env('WHATSAPP_ORDER_READY_TEMPLATE'),
        |     'language' => 'ar',
        |     'account'  => 'default',
        |     'from'     => 'main',
        | ],
        */
        'templates' => [],

        // Check params against the approved Meta definition before sending (cached).
        'validate_templates'  => env('DELIVRA_WHATSAPP_VALIDATE_TEMPLATES', false),
        'templates_cache_ttl' => env('DELIVRA_WHATSAPP_TEMPLATES_CACHE_TTL', 3600),

        'webhook' => [
            'enabled'      => env('DELIVRA_WHATSAPP_WEBHOOK', false),
            'path'         => env('DELIVRA_WHATSAPP_WEBHOOK_PATH', 'delivra/whatsapp/webhook'),
            'verify_token' => env('DELIVRA_WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
            'middleware'   => [],

            // Seconds to remember processed inbound message ids (Meta retries webhooks).
            'deduplicate_for' => 86400,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging (HTTP v1)
    |--------------------------------------------------------------------------
    |
    | Each project is one Firebase project with its service account.
    | Use "credentials" (path to the JSON file, or the JSON itself), or the
    | three single values when you keep them in .env.
    */

    'fcm' => [
        'default' => env('DELIVRA_FCM_PROJECT', 'default'),

        'projects' => [
            'default' => [
                'credentials'  => env('DELIVRA_FCM_CREDENTIALS'),
                'project_id'   => env('DELIVRA_FCM_PROJECT_ID'),
                'client_email' => env('DELIVRA_FCM_CLIENT_EMAIL'),
                'private_key'  => env('DELIVRA_FCM_PRIVATE_KEY'),
            ],
        ],

        // Notification channel name. Null skips registration, via() can still use FcmChannel::class.
        'channel' => env('DELIVRA_FCM_CHANNEL', 'fcm'),

        // Parallel requests per chunk of tokens.
        'concurrency' => env('DELIVRA_FCM_CONCURRENCY', 50),

        // Transient failures (429, 5xx) are retried once. Max seconds to wait, Retry-After is capped by it.
        'retry_max_delay' => env('DELIVRA_FCM_RETRY_MAX_DELAY', 5),

        'url'       => env('DELIVRA_FCM_URL', 'https://fcm.googleapis.com'),
        'iid_url'   => env('DELIVRA_FCM_IID_URL', 'https://iid.googleapis.com'),
        'oauth_url' => env('DELIVRA_FCM_OAUTH_URL', 'https://oauth2.googleapis.com/token'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Web Push (VAPID)
    |--------------------------------------------------------------------------
    |
    | Browser push without Firebase. Needs minishlink/web-push.
    | php artisan delivra:webpush-vapid generates the keys. Keep them: new keys
    | stop every saved subscription.
    */

    'webpush' => [
        'vapid' => [
            // a mailto: or https: contact for the push services. Falls back to APP_URL.
            'subject'     => env('DELIVRA_WEBPUSH_SUBJECT'),
            'public_key'  => env('DELIVRA_WEBPUSH_PUBLIC_KEY'),
            'private_key' => env('DELIVRA_WEBPUSH_PRIVATE_KEY'),
        ],

        // Notification channel name. Null skips registration, via() can still use WebPushChannel::class.
        'channel' => env('DELIVRA_WEBPUSH_CHANNEL', 'webpush'),

        // Defaults for every push. A message can set its own ttl(), urgency() and topic().
        'ttl'     => env('DELIVRA_WEBPUSH_TTL', 2419200),
        'urgency' => env('DELIVRA_WEBPUSH_URGENCY'),
        'topic'   => null,

        // Pads payloads to hide their length. False helps old Firefox for Android.
        'automatic_padding' => true,

        // Delete a subscription model when its push service answers 404 or 410.
        'delete_expired' => env('DELIVRA_WEBPUSH_DELETE_EXPIRED', true),

        // Used by the HasPushSubscriptions trait and the published migration.
        'subscriptions' => [
            'model'      => RSE\Delivra\WebPush\Models\PushSubscription::class,
            'table'      => 'push_subscriptions',
            'connection' => null,

            // Key type of the models that own subscriptions: int, uuid or ulid.
            // Null follows Schema::morphUsingUuids() or morphUsingUlids(), integers otherwise.
            'morph_key' => env('DELIVRA_WEBPUSH_MORPH_KEY'),

            // Owner attribute stored in subscribable_id. Null uses the primary key.
            // Set it (e.g. 'uuid') when primary keys differ between synced databases. morph_key must match its type.
            'owner_key' => env('DELIVRA_WEBPUSH_OWNER_KEY'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | In-App Notifications
    |--------------------------------------------------------------------------
    |
    | Bell notifications in their own table. Text is stored as translation keys
    | and rendered in the reader's locale. Publish the migration with
    | php artisan vendor:publish --tag=delivra-in-app-migrations
    */

    'in_app' => [
        // Notification channel name. Null skips registration, via() can still use InAppChannel::class.
        'channel' => env('DELIVRA_IN_APP_CHANNEL', 'in_app'),

        'model'      => RSE\Delivra\InApp\Models\InAppNotification::class,
        'table'      => 'in_app_notifications',
        'connection' => null,

        // Key type of the receivers: int, uuid or ulid. Null follows Schema::morphUsingUuids() or
        // morphUsingUlids(), integers otherwise. Subject, causer and scope take any key type.
        'morph_key' => env('DELIVRA_IN_APP_MORPH_KEY'),

        // Receiver attribute stored in notifiable_id. Null uses the primary key.
        // Set it (e.g. 'uuid') when primary keys differ between synced databases. morph_key must match its type.
        // Broadcast channel names keep the primary key, as Laravel's own channels do.
        'owner_key' => env('DELIVRA_IN_APP_OWNER_KEY'),

        // Carbon translatedFormat() formats for InApp::date() and InApp::datetime().
        'date_format'     => 'j F Y',
        'datetime_format' => 'j F Y, g:i a',

        // Rows older than this go with model:prune. Null keeps everything. Delivra schedules nothing.
        'prune_after_days' => env('DELIVRA_IN_APP_PRUNE_AFTER_DAYS'),

        // Broadcast each new notification to the receiver's private channel.
        'broadcast' => env('DELIVRA_IN_APP_BROADCAST', false),

        // The JSON shape of one notification in the routes. Extend it to add fields.
        'resource' => RSE\Delivra\InApp\Http\Resources\InAppNotificationResource::class,

        'routes' => [
            'enabled'      => env('DELIVRA_IN_APP_ROUTES', false),
            'prefix'       => 'in-app-notifications',
            'middleware'   => ['api', 'auth:sanctum'],
            'name'         => 'delivra.in-app.',
            'max_per_page' => 50,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Digest Emails
    |--------------------------------------------------------------------------
    |
    | One email with many notifications. List "digest" in via() in place of
    | "mail". Publish the migration with
    | php artisan vendor:publish --tag=delivra-digest-migrations
    | and schedule delivra:digest-send, Delivra schedules nothing.
    */

    'digest' => [
        // Notification channel name. Null skips registration, via() can still use DigestChannel::class.
        'channel' => env('DELIVRA_DIGEST_CHANNEL', 'digest'),

        'model'      => RSE\Delivra\Digest\Models\DigestItem::class,
        'table'      => 'notification_digest_items',
        'connection' => null,

        // now, hourly, daily, weekly, or a number of minutes. For categories without their own.
        'frequency' => 'daily',

        // 'expiry' => ['label' => 'notifications.categories.expiry', 'frequency' => 'weekly'],
        'categories' => [],

        // Daily and weekly digests, in the receiver's timezone (InApp::timezoneUsing()).
        'time'    => '08:00',
        'weekday' => 'sunday',

        // Leave out lines the user already read or archived in the bell.
        'skip_read' => true,

        // Lines shown in one email. The rest is counted, not shown.
        'max_items' => 50,

        'retry_minutes'       => 10,
        'give_up_after_hours' => 24,

        // Extend it to change the email or to add a channel.
        'notification' => RSE\Delivra\Digest\Notifications\DigestNotification::class,

        // Color of the line titles that link somewhere. Use your brand color.
        'color' => '#1D4ED8',

        // Route name of the app's notifications page, for a button in the email.
        'inbox_route' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Client Configuration
    |--------------------------------------------------------------------------
    |
    | Global timeouts and retries for all drivers to prevent hanging.
    */

    'http' => [
        'timeout'         => env('DELIVRA_HTTP_TIMEOUT', 10),
        'connect_timeout' => env('DELIVRA_HTTP_CONNECT_TIMEOUT', 5),
        'retries'         => env('DELIVRA_HTTP_RETRIES', 3),
        'retry_delay'     => env('DELIVRA_HTTP_RETRY_DELAY', 100),
    ],
];
