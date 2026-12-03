<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
    'firebase' => [
        'api_key' => env('FIREBASE_API_KEY'),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'app_id' => env('FIREBASE_APP_ID'),
        'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID'),
    ],
    'payments' => [
        'cashback_percent' => env('PAYMENT_CASHBACK_PERCENT', 0),
        'cashfree' => [
            'app_id' => env('CASHFREE_APP_ID'),
            'secret_key' => env('CASHFREE_SECRET_KEY'),
            'api_version' => env('CASHFREE_API_VERSION', '2023-08-01'),
            'environment' => env('CASHFREE_ENV', 'sandbox'),
            'webhook_secret' => env('CASHFREE_WEBHOOK_SECRET'),
            'customer_phone_country_code' => env('CASHFREE_CUSTOMER_PHONE_COUNTRY_CODE', '91'),
        ],
        'razorpay' => [
            'key_id' => env('RAZORPAY_KEY_ID'),
            'key_secret' => env('RAZORPAY_KEY_SECRET'),
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
            'base_url' => env('RAZORPAY_API_BASE_URL', 'https://api.razorpay.com/v1'),
        ],
        'phonepe' => [
            'client_id' => env('PHONEPE_CLIENT_ID'),
            'client_secret' => env('PHONEPE_CLIENT_SECRET'),
            'client_version' => env('PHONEPE_CLIENT_VERSION'),
            'environment' => env('PHONEPE_ENV', 'sandbox'),
            'webhook_username' => env('PHONEPE_WEBHOOK_USERNAME'),
            'webhook_password' => env('PHONEPE_WEBHOOK_PASSWORD'),
        ],
        'easebuzz' => [env('EASEBUZZ_MERCHANT_KEY'), env('EASEBUZZ_SALT')],
        'payu' => [env('PAYU_MERCHANT_KEY'), env('PAYU_SALT')],
    ],
    'travel' => [
        'flight' => [
            'base_url' => env('FLIGHT_API_BASE_URL'),
            'api_key' => env('FLIGHT_API_KEY'),
            'api_secret' => env('FLIGHT_API_SECRET'),
            'agency_code' => env('FLIGHT_AGENCY_CODE'),
            'environment' => env('FLIGHT_ENV', 'sandbox'),
        ],
        'rail' => [
            'base_url' => env('RAIL_API_BASE_URL'),
            'client_id' => env('RAIL_CLIENT_ID'),
            'client_secret' => env('RAIL_CLIENT_SECRET'),
            'agent_id' => env('RAIL_AGENT_ID'),
            'webhook_secret' => env('RAIL_WEBHOOK_SECRET'),
        ],
        'bus' => [
            'base_url' => env('BUS_API_BASE_URL'),
            'username' => env('BUS_API_USERNAME', env('BUS_API_CONSUMER_KEY')),
            'password' => env('BUS_API_PASSWORD', env('BUS_API_CONSUMER_SECRET')),
            'consumer_key' => env('BUS_API_CONSUMER_KEY'),
            'consumer_secret' => env('BUS_API_CONSUMER_SECRET'),
        ],
    ],
    'sms' => [
        'default_provider' => env('SMS_DEFAULT_PROVIDER', 'msg91'),
        'msg91' => [
            'auth_key' => env('MSG91_AUTH_KEY'),
            'template_id' => env('MSG91_TEMPLATE_ID'),
            'sender_id' => env('MSG91_SENDER_ID'),
        ],
        'twilio' => [
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from_number' => env('TWILIO_FROM_NUMBER'),
        ],
    ],
    'whatsapp' => [
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    ],
    'weather' => [
        'openweather_api_key' => env('OPENWEATHER_API_KEY'),
    ],
    'maps' => [
        'google_api_key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
