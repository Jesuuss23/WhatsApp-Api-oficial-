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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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
    'whatsapp' => [
    'token'                 => env('WHATSAPP_TOKEN'),
    'phone_number_id'       => env('WHATSAPP_PHONE_NUMBER_ID'),
    'business_account_id'   => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'app_secret'            => env('WHATSAPP_APP_SECRET'),
    'verify_token'          => env('WHATSAPP_VERIFY_TOKEN'),
    'graph_version'         => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    ],
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],
    // Entrar con Google (solo usuarios que ya existen). Vacío = botón oculto.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
    ],
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // Modelo para transcribir audios cuando no hay Whisper (o falla).
        'transcription_model' => env('GEMINI_TRANSCRIPTION_MODEL', 'gemini-2.5-flash'),
    ],
    // Transcripción con Whisper en Groq (opcional, llaves gsk_…).
    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
    ],
    // Sala de voz de las auditorías. LiveKit Cloud o un servidor propio:
    // para cambiar de uno a otro solo se cambian estas tres variables.
    'livekit' => [
        'url' => env('LIVEKIT_URL'), // wss://tu-proyecto.livekit.cloud
        'api_key' => env('LIVEKIT_API_KEY'),
        'api_secret' => env('LIVEKIT_API_SECRET'),
    ],

];
