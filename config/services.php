<?php

return [
    'sslcommerz' => [
        'store_id' => env('SSLCOMMERZ_STORE_ID'),
        'store_password' => env('SSLCOMMERZ_STORE_PASSWORD'),
        'base_url' => env('SSLCOMMERZ_SANDBOX', true) ? 'https://sandbox.sslcommerz.com' : 'https://securepay.sslcommerz.com',
    ],
    'steadfast' => [
        'base_url' => env('STEADFAST_BASE_URL', 'https://portal.packzy.com/api/v1'),
        'timeout' => (int) env('STEADFAST_TIMEOUT', 30),
        'connect_timeout' => (int) env('STEADFAST_CONNECT_TIMEOUT', 10),
    ],
    // Paperfly does not publish a public API specification. The base URL, endpoint paths,
    // and payload shape below are placeholders based on common merchant integrations and
    // MUST be confirmed against the API document Paperfly gives each merchant on
    // onboarding (see PaperflyClient). Update PAPERFLY_BASE_URL once confirmed.
    'paperfly' => [
        'base_url' => env('PAPERFLY_BASE_URL', 'https://api.paperfly.com.bd/MerchantOrderApi'),
        'timeout' => (int) env('PAPERFLY_TIMEOUT', 30),
        'connect_timeout' => (int) env('PAPERFLY_CONNECT_TIMEOUT', 10),
    ],
    // Pathao's merchant API is publicly documented (merchant.pathao.com/api-docs), but that
    // portal could not be reached to confirm these details directly in this session. The base
    // URLs, endpoint paths, and payload field names below are corroborated across several
    // independent third-party Pathao integration packages, but double-check them against the
    // API document in your own Pathao merchant dashboard before going live (see PathaoClient).
    'pathao' => [
        'sandbox_base_url' => env('PATHAO_SANDBOX_BASE_URL', 'https://courier-api-sandbox.pathao.com'),
        'live_base_url' => env('PATHAO_LIVE_BASE_URL', 'https://api-hermes.pathao.com'),
        'timeout' => (int) env('PATHAO_TIMEOUT', 30),
        'connect_timeout' => (int) env('PATHAO_CONNECT_TIMEOUT', 10),
    ],
    'fraudbd' => [
        'api_key'  => env('FRAUDBD_API_KEY', ''),
        'base_url' => 'https://fraudbd.com',
        'timeout'  => 10,
    ],
];
// Will be appended below
