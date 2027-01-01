<?php

return [
    'file_server' => [
        'url' => env('FILE_SERVER_URL'),
        'api_key' => env('FILE_SERVER_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storefront public base URL
    |--------------------------------------------------------------------------
    |
    | Used by the reseller portal when building copyable product referral links.
    | Example: https://store.example.com (no trailing slash required).
    | The storefront application continues to use its own APP_URL separately.
    |
    */
    'storefront' => [
        'public_url' => env('STOREFRONT_PUBLIC_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Feeder ↔ Sellora Integration API
    |--------------------------------------------------------------------------
    |
    | Isolated B2B surface under /api/integration/v1. Does not reuse file-server
    | API keys or storefront tokens. environment_namespace prevents cross-env
    | identity collisions when mapping companies.uuid externally.
    |
    */
    'integration' => [
        'environment_namespace' => env('FEEDER_INTEGRATION_ENV', ''),
        'clock_skew_seconds' => (int) env('FEEDER_INTEGRATION_CLOCK_SKEW_SECONDS', 300),
        'nonce_ttl_seconds' => (int) env('FEEDER_INTEGRATION_NONCE_TTL_SECONDS', 600),
        'feature_disabled' => filter_var(
            env('FEEDER_INTEGRATION_FEATURE_DISABLED', false),
            FILTER_VALIDATE_BOOL
        ),
        'rate_limit_per_minute' => (int) env('FEEDER_INTEGRATION_RATE_LIMIT_PER_MINUTE', 120),
        'bizbot_webhook_url' => env('FEEDER_BIZBOT_WEBHOOK_URL', ''),
        'bizbot_webhook_secret' => env('FEEDER_BIZBOT_WEBHOOK_SECRET', ''),
        'webhook_timeout_seconds' => (int) env('FEEDER_INTEGRATION_WEBHOOK_TIMEOUT_SECONDS', 10),
        'webhook_max_attempts' => (int) env('FEEDER_INTEGRATION_WEBHOOK_MAX_ATTEMPTS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Supplier registration invitation
    |--------------------------------------------------------------------------
    |
    | Fixed invitation URL for supplier onboarding. Independent of reseller
    | referral codes and introducer bonus relationships.
    | SUPPLIER_PORTAL_PUBLIC_URL: public base URL of the supplier portal
    |   (example: https://supplier.example.com — trailing slash optional).
    | SUPPLIER_REGISTRATION_INVITATION_CODE: shared secret query value.
    | Change either value via environment configuration without code changes.
    |
    */
    'supplier_registration' => [
        'portal_public_url' => env('SUPPLIER_PORTAL_PUBLIC_URL'),
        'invitation_code' => env('SUPPLIER_REGISTRATION_INVITATION_CODE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reseller registration public URL
    |--------------------------------------------------------------------------
    |
    | Canonical reseller portal base URL used when admin or reseller screens
    | build copyable referral registration links.
    | RESELLER_PORTAL_PUBLIC_URL: example https://reseller.feederglobal.tech
    | (trailing slash optional). Independent of the current request host.
    | When unset, referral links use https://reseller.feederglobal.tech.
    |
    */
    'reseller_registration' => [
        'portal_public_url' => env('RESELLER_PORTAL_PUBLIC_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Market commercial identifiers
    |--------------------------------------------------------------------------
    |
    | market_number lives on the markets table. Timezones drive YY / DDD and
    | the daily order_number sequence key (never use UTC for business dates).
    |
    */
    'markets' => [
        'timezones' => [
            'lk' => 'Asia/Colombo',
            'my' => 'Asia/Kuala_Lumpur',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Settlement scheduling (supplier + reseller)
    |--------------------------------------------------------------------------
    |
    | Daily batch create+generate runs from the host app scheduler (feeder-admin).
    | scheduled_actor_user_id is recorded as batches.generated_by for SCHEDULED runs.
    | Supplier and reseller daily commands share this actor/time configuration.
    | Monthly introducer bonus generation uses the same actor. Its clock is the
    | westernmost configured market timezone, not schedule_timezone.
    |
    */
    'settlement' => [
        'scheduled_actor_user_id' => env('FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID'),
        'schedule_time' => env('FEEDER_SETTLEMENT_SCHEDULE_TIME', '23:30'),
        'schedule_timezone' => env('FEEDER_SETTLEMENT_SCHEDULE_TIMEZONE', 'Asia/Colombo'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Introducer bonus own-order target
    |--------------------------------------------------------------------------
    |
    | Production default is 1,000. Manual and scheduled generation both read
    | monthly_own_order_target. FEEDER_INTRODUCER_BONUS_OWN_ORDER_TARGET is a
    | temporary testing override. Restore production by removing that
    | environment variable. Do not change the default of 1,000 below.
    |
    */
    'introducer_bonus' => [
        'monthly_own_order_target' => (int) env(
            'FEEDER_INTRODUCER_BONUS_OWN_ORDER_TARGET',
            \Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService::TARGET_OWN_ORDERS,
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Courier credentials encryption
    |--------------------------------------------------------------------------
    |
    | Supplier courier account secrets are stored encrypted in the shared DB.
    | Every host app that reads/writes those rows MUST use the same key.
    | Do not use each app's APP_KEY for this — APP_KEY is per-portal (sessions).
    |
    | FEEDER_CREDENTIALS_KEY: primary key (base64:... or raw).
    | FEEDER_CREDENTIALS_PREVIOUS_KEYS: comma-separated keys still accepted for decrypt
    | (key rotation / legacy APP_KEY ciphertext).
    |
    */
    'credentials_encryption_key' => env('FEEDER_CREDENTIALS_KEY'),
    'credentials_encryption_previous_keys' => array_values(array_filter(array_map(
        static fn (string $key): string => trim($key),
        explode(',', (string) env('FEEDER_CREDENTIALS_PREVIOUS_KEYS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Courier booking adapters
    |--------------------------------------------------------------------------
    |
    | Map courier codes to CourierBookingAdapter implementations.
    | Lookups for districts/cities remain local (courier_cities).
    | Only shipment booking uses these adapters.
    |
    | Example:
    | 'ROYAL' => \App\Couriers\RoyalCourierBookingAdapter::class,
    |
    */
    'courier_booking_adapters' => [
        'ROYAL' => \Feeder\Core\Services\Courier\Curfox\RoyalBookingAdapter::class,
        'TRANSEXPRESS' => \Feeder\Core\Services\Courier\TransExpress\TransExpressBookingAdapter::class,
        'FARDAR' => \Feeder\Core\Services\Courier\Fardar\FardarBookingAdapter::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Courier tracking adapters
    |--------------------------------------------------------------------------
    |
    | Map courier codes to CourierTrackingAdapter implementations.
    | Unregistered couriers fail closed and do not expose live tracking.
    |
    */
    'courier_tracking_adapters' => [
        'ROYAL' => \Feeder\Core\Services\Courier\Curfox\RoyalTrackingAdapter::class,
        'TRANSEXPRESS' => \Feeder\Core\Services\Courier\TransExpress\TransExpressTrackingAdapter::class,
    ],

    'courier_tracking' => [
        'connect_timeout_seconds' => (int) env('COURIER_TRACKING_CONNECT_TIMEOUT_SECONDS', 5),
        'timeout_seconds' => (int) env('COURIER_TRACKING_TIMEOUT_SECONDS', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Courier credential schemas
    |--------------------------------------------------------------------------
    |
    | Map courier codes to CourierCredentialSchema implementations.
    | Unregistered codes fall back to GenericCourierCredentialSchema.
    |
    | Example:
    | 'ROYAL' => \App\Couriers\RoyalCredentialSchema::class,
    |
    */
    'courier_credential_schemas' => [
        'ROYAL' => \Feeder\Core\Services\Courier\CredentialSchema\RoyalExpressCredentialSchema::class,
        'TRANSEXPRESS' => \Feeder\Core\Services\Courier\CredentialSchema\TransExpressCredentialSchema::class,
        'FARDAR' => \Feeder\Core\Services\Courier\CredentialSchema\FardarCredentialSchema::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Courier connection testers
    |--------------------------------------------------------------------------
    |
    | Map courier codes to CourierConnectionTester implementations.
    | Missing testers return "not available" — never fake success.
    |
    | Example:
    | 'ROYAL' => \App\Couriers\RoyalConnectionTester::class,
    |
    */
    'courier_connection_testers' => [
        'ROYAL' => \Feeder\Core\Services\Courier\Curfox\CurfoxConnectionTester::class,
        'TRANSEXPRESS' => \Feeder\Core\Services\Courier\TransExpress\TransExpressConnectionTester::class,
        'FARDAR' => \Feeder\Core\Services\Courier\Fardar\FardarConnectionTester::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Curfox (ROYAL) location master-data sync
    |--------------------------------------------------------------------------
    |
    | Provider-level credentials for importing courier_states / courier_cities.
    | These are NOT supplier courier account credentials.
    | Prefer config('services.curfox.*') in host apps; this is the package fallback.
    |
    */
    'curfox' => [
        'base_url' => env('CURFOX_BASE_URL', 'https://v2-dashboards.api.curfox.com'),
        'token' => env('CURFOX_TOKEN'),
        'tenant' => env('CURFOX_TENANT', 'royalexpress'),
    ],

    /*
    |--------------------------------------------------------------------------
    | TransExpress location master-data sync
    |--------------------------------------------------------------------------
    |
    | Provider-level base URL for importing courier_states / courier_cities.
    | Location endpoints require no authentication.
    | Prefer config('services.transexpress.*') in host apps; this is the package fallback.
    |
    */
    'transexpress' => [
        'base_url' => env('TRANSEXPRESS_BASE_URL', 'https://portal.transexpress.lk/api'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fardar Domestic booking / create-parcel
    |--------------------------------------------------------------------------
    |
    | Provider-level base URL for form-urlencoded create-parcel requests.
    | Supplier Client ID / API Key live in supplier_courier_accounts — never here.
    | Prefer config('services.fardar.*') in host apps; this is the package fallback.
    |
    */
    'fardar' => [
        'base_url' => env('FARDAR_BASE_URL', 'https://www.fdedomestic.com'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fardar location cleanup (test seam)
    |--------------------------------------------------------------------------
    |
    | When true, FardarLocationCleanupService throws after deleting cities so
    | the surrounding DB transaction rolls back. Used only by feature tests.
    |
    */
    'fardar_cleanup_force_fail_after_cities' => false,

    /*
    |--------------------------------------------------------------------------
    | iPromo SMS gateway (registration OTP)
    |--------------------------------------------------------------------------
    |
    | Credentials stay in environment configuration only.
    | status=SENDING with status_code=100 means accepted for processing,
    | not proof of handset delivery.
    |
    */
    'sms' => [
        'ipromo' => [
            'endpoint' => env('IPROMO_ENDPOINT', 'https://apiv2.ipromo.lk/post/send-sms/'),
            'username' => env('IPROMO_USERNAME'),
            'api_key' => env('IPROMO_API_KEY'),
            'sender_id' => env('IPROMO_SENDER_ID', 'E'),
            'country_code' => env('IPROMO_COUNTRY_CODE', '94'),
            'message_class' => env('IPROMO_MESSAGE_CLASS', '1'),
            'content_type' => env('IPROMO_CONTENT_TYPE', 'T'),
            'delivery_report' => env('IPROMO_DELIVERY_REPORT', '0'),
            'timeout_seconds' => (int) env('IPROMO_TIMEOUT_SECONDS', 15),
            'otp_message_template' => env(
                'IPROMO_OTP_MESSAGE_TEMPLATE',
                'Your Feeder verification code is {otp}. It expires in 5 minutes.'
            ),
        ],
        'otp' => [
            'length' => 6,
            'ttl_seconds' => 300,
            'resend_cooldown_seconds' => 60,
            'max_verify_attempts' => 5,
            'verified_ttl_seconds' => 1800,
            'send_max_attempts_per_phone' => 5,
            'send_decay_seconds' => 3600,
            'send_max_attempts_per_ip' => 10,
            'verify_max_attempts_per_phone' => 15,
            'verify_decay_seconds' => 3600,
            'verify_max_attempts_per_ip' => 30,
        ],
    ],
];
