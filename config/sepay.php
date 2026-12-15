<?php

return [
    'api_token'      => env('SEPAY_API_TOKEN', env('SEPAY_API_KEY')),
    'api_key'        => env('SEPAY_API_KEY', env('SEPAY_API_TOKEN')),
    'account_number' => env('SEPAY_ACCOUNT_NUMBER', ''),
    'bank_name'      => env('SEPAY_BANK_NAME', 'TPBank'),
    'account_holder' => env('SEPAY_ACCOUNT_HOLDER', 'NGUYEN LE MINH TUAN'),
    'qr_template'    => env('SEPAY_QR_TEMPLATE', 'compact'),
    'pattern'        => env('SEPAY_MATCH_PATTERN', 'DH'),
    'webhook_token'  => env('SEPAY_WEBHOOK_TOKEN', null),
];
