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

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'chat_model' => env('GEMINI_CHAT_MODEL', 'gemini-3.6-flash'),
        'fallback_chat_model' => env('GEMINI_FALLBACK_CHAT_MODEL', 'gemini-3.5-flash'),
        'embedding_model' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-001'),
    ],

    // Nhà cung cấp AI qua gateway. AI_PROVIDER=openai gọi {AI_BASE_URL}/chat/completions,
    // AI_PROVIDER=anthropic gọi {AI_BASE_URL}/messages; GeminiService dùng thay cho Google Gemini.
    'ai' => [
        'provider' => env('AI_PROVIDER', 'gemini'),
        'base_url' => env('AI_BASE_URL'),
        'key' => env('AI_API_KEY'),
        'chat_model' => env('AI_CHAT_MODEL'),
        'embedding_model' => env('AI_EMBEDDING_MODEL'),
        // Mức suy luận của model (low/medium/high). "low" nhanh gấp ~2 lần với glm-5.3-flash.
        'reasoning_effort' => env('AI_REASONING_EFFORT', 'low'),
    ],

];
