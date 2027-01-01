<?php
/**
 * Validated application configuration.
 * Secrets come ONLY from .env (see .env.example). Non-secret defaults live
 * here; a super admin may override some of them at runtime in app_settings.
 * This file is included by api/App.php which merges .env values and then
 * validates the result, failing with a friendly message if something is off.
 */
return [
    'app_name'        => 'SMS Hub',
    'app_tagline'     => 'Send and receive SMS & MMS from your NetSapiens numbers',
    'default_country' => 'PH',              // used to normalise manual number entry
    'default_timezone' => 'Asia/Manila',    // IANA timezone for new users/rules

    // Country calling codes for number normalisation (extend as needed).
    'country_calling_codes' => [
        'PH' => '63', 'US' => '1', 'CA' => '1', 'SG' => '65', 'MY' => '60',
        'ID' => '62', 'TH' => '66', 'VN' => '84', 'JP' => '81', 'KR' => '82',
        'AU' => '61', 'NZ' => '64', 'GB' => '44', 'IE' => '353', 'DE' => '49',
        'FR' => '33', 'ES' => '34', 'IT' => '39', 'NL' => '31', 'IN' => '91',
        'AE' => '971', 'SA' => '966', 'QA' => '974', 'HK' => '852', 'TW' => '886',
    ],

    'ns' => [
        // NS_SERVER / NS_API_KEY come from .env
        'timeout_seconds'      => 20,
        'connect_timeout_seconds' => 8,
        // Retries: only for idempotent GETs (exponential backoff). Sends are
        // NEVER blindly retried (a timeout may mean the message was sent).
        'get_retries'          => 3,
        // How a brand-new thread is created (see docs/ARCHITECTURE.md §2).
        'new_session_strategy' => 'generated_id', // generated_id | start_endpoint
        // MMS requires `message` in the docs example. 'empty' sends "" first;
        // 'placeholder' falls back to sending placeholder text with the media.
        'mms_empty_message_mode' => 'empty',
        'mms_placeholder_text'   => 'media',
        // Subscriptions: 'per_domain' creates one per known domain (works for
        // reseller-scoped keys); 'all' uses domain="*"/user="*" (super scope).
        'subscription_scope'     => 'per_domain',
        'subscription_expires_days' => 3650,
        'subscription_renew_before_days' => 30,
    ],

    'mms' => [
        'allowed_mimes'      => ['image/jpeg', 'image/png', 'image/gif'],
        'max_upload_bytes'   => 10485760,   // 10 MB untouched upload ceiling
        'max_bytes'          => 600000,     // resized target ceiling (VERIFY on your server)
        'max_dimension'      => 1280,       // longest side in pixels (VERIFY)
        'jpeg_quality_start' => 85,         // stepped down until it fits
        'jpeg_quality_min'   => 40,
    ],

    'bulk' => [
        'max_rows'           => 10000,
        'rate_per_minute'    => 120,        // outbound sends/min across bulk workers
        'max_message_chars'  => 1600,
    ],

    'auto_reply' => [
        'cooldown_minutes'        => 60,    // per (number, contact) between replies
        'max_per_hour_per_contact' => 3,    // extra loop guard
        'stop_keywords' => ['STOP','END','QUIT','UNSUBSCRIBE','CANCEL','OPTOUT'],
        'start_keywords' => ['START','UNSTOP','YES','SUBSCRIBE'],
    ],

    'email' => [
        // SMTP_* come from .env. mode: smtp | log (.eml files in data/emails)
        'mode'                 => 'smtp',
        'attach_max_bytes'     => 2097152,  // attach MMS up to this; else secure link
        'link_expiry_hours'    => 72,
        'max_retries'          => 4,
    ],

    'security' => [
        'session_lifetime_hours' => 12,
        'login_max_attempts'     => 5,
        'login_lock_minutes'     => 15,
        'password_min_length'    => 10,
        'cookie_secure'          => null,   // null = auto (HTTPS detection)
    ],

    'retention' => [
        'error_logs_days'    => 90,
        'webhook_events_days' => 90,
        'jobs_days'          => 60,
        'password_resets_days' => 7,
    ],

    'sync' => [
        'reconcile_every_minutes' => 5,     // scheduled reconciliation pass
        'backfill_page_size'      => 100,   // sessions/messages per API page
        'backfill_max_pages'      => 50,    // safety cap per sync run
    ],

    'features' => [
        'bulk'        => true,
        'mms'         => true,
        'email_notifications' => true,
        'auto_replies' => true,
        'scheduled'   => true,
        'contacts_sync' => true,
    ],

    // Provider tags allowed in the contacts `tag` column (CSV import validates).
    'provider_tags' => ['customer', 'lead', 'vendor', 'internal', 'personal', 'other'],
];
