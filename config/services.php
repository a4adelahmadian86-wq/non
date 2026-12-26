<?php

$voiceLocalOnly = filter_var(env('FARAST_VOICE_LOCAL_SPEECH_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
$remoteBatchDefault = ! $voiceLocalOnly;

return [
    // Central online assistant gateway. Set FARAST_AI_GATEWAY_URL empty only to use the compatibility provider path.
    'ai_gateway' => [
        // Keep the existing primary endpoint unchanged; the optional secondary AI gateway is a fallback.
        'url' => env('FARAST_AI_GATEWAY_URL', 'https://voice-typing-r5r7.onrender.com'),
        'token' => env('FARAST_VOICE_TOKEN', ''),
        'health_url' => env('FARAST_AI_GATEWAY_HEALTH_URL', $voiceLocalOnly ? 'http://127.0.0.1:7008/ready' : ''),
        'model' => env('FARAST_AI_GATEWAY_MODEL', 'farast-general'),
        'fallback_url' => env('FARAST_AI_GATEWAY_FALLBACK_URL', ''),
        'fallback_token' => env('FARAST_AI_GATEWAY_FALLBACK_TOKEN', ''),
        'fallback_model' => env('FARAST_AI_GATEWAY_FALLBACK_MODEL', '@cf/openai/gpt-oss-20b'),
        'fallback_gateway_id' => env('FARAST_AI_GATEWAY_FALLBACK_GATEWAY_ID', 'default'),
    ],

    // Isolated product-quality supervisor. This never uses the existing voice/AI gateway.
    // Internal authenticated channel used by the Product Supervisor to lease provider keys.
    'product_ai' => [
        // Explicit opt-in for private local testing only; never enabled by the Windows setup helper.
        'gemini_free_local_testing' => env('PRODUCT_AI_GEMINI_FREE_LOCAL_TESTING', false),
    ],
    'product_ai_broker_token' => env('PRODUCT_AI_BROKER_TOKEN', ''),
    'product_ai_broker_url' => env('PRODUCT_AI_BROKER_URL', ''),
    'product_supervisor' => [
        // Keep the existing primary endpoint unchanged; the optional secondary Product Supervisor endpoint is a fallback.
        'url' => env('FARAST_PRODUCT_SUPERVISOR_URL', ''),
        'token' => env('FARAST_PRODUCT_SUPERVISOR_TOKEN', ''),
        'fallback_url' => env('FARAST_PRODUCT_SUPERVISOR_FALLBACK_URL', ''),
        'fallback_token' => env('FARAST_PRODUCT_SUPERVISOR_FALLBACK_TOKEN', ''),
        'timeout' => max(10, min(180, (int) env('FARAST_PRODUCT_SUPERVISOR_TIMEOUT', 180))),
        'file_timeout' => max(300, min(540, (int) env('FARAST_PRODUCT_SUPERVISOR_FILE_TIMEOUT', 540))),
        // Product AI privacy is independent from the voice assistant's local-only setting.
        'local_only' => filter_var(env('FARAST_PRODUCT_SUPERVISOR_LOCAL_ONLY', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
    ],

    'files' => [
        'key' => env('FILES_API_KEY'),
    ],

    'groq' => [
        'key' => env('GROQ_API_KEY'),
    ],

    // OpenAI Responses API (default model: GPT-6.3 Astra). Configured on the
    // deployment via env; the existing assistant and editor paths use it first.
    'openai' => [
        'key' => env('OPENAI_API_KEY', env('FARAST_OPENAI_API_KEY', '')),
        'model' => env('OPENAI_MODEL', 'gpt-6.3-astra'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],

    // A successful manual provider probe expires after this many seconds.
    'provider_health_freshness_seconds' => max(60, (int) env('PROVIDER_HEALTH_FRESHNESS_SECONDS', 86400)),

    // Speech gateway URLs. Production defaults point to the existing Render service.
    'voice' => [
        'local_only' => $voiceLocalOnly,
        // Online deployments use Render batch ASR/TTS by default. Local development
        // remains opt-in when FARAST_VOICE_LOCAL_SPEECH_ENABLED=true.
        'remote_batch_enabled' => filter_var(env('FARAST_VOICE_REMOTE_BATCH_ENABLED', $remoteBatchDefault), FILTER_VALIDATE_BOOLEAN),
    ],

    // Isolated narration for stored product documents; never routes through the live assistant.
    'document_audio' => [
        'url' => env('FARAST_DOCUMENT_AUDIO_URL', ''),
        'token' => env('FARAST_DOCUMENT_AUDIO_TOKEN', ''),
        'voice_id' => 'farast-document-fa-male-37-v1',
    ],

    'voice_asr' => [
        'url' => env('FARAST_VOICE_ASR_URL', filter_var(env('FARAST_VOICE_LOCAL_SPEECH_ENABLED', false), FILTER_VALIDATE_BOOLEAN) ? '' : 'https://voice-typing-r5r7.onrender.com/v1/transcribe'),
        'token' => env('FARAST_VOICE_ASR_TOKEN', env('FARAST_VOICE_TOKEN')),
    ],
    'voice_tts' => [
        'url' => env('FARAST_VOICE_TTS_URL', filter_var(env('FARAST_VOICE_LOCAL_SPEECH_ENABLED', false), FILTER_VALIDATE_BOOLEAN) ? 'http://127.0.0.1:7007/v1/synthesize' : 'https://voice-typing-r5r7.onrender.com/v1/synthesize'),
        'token' => env('FARAST_VOICE_TTS_TOKEN', env('FARAST_VOICE_TOKEN')),
        // Keep this identifier pinned to one single-speaker model on the TTS host.
        'voice_id' => env('FARAST_VOICE_TTS_VOICE_ID', 'farast-fa-male-v1'),
    ],

    'voice_stream' => [
        // The online conversation WebSocket is hosted on Render; local Laravel only
        // issues short-lived session tokens and never needs to be reachable by Render.
        'url' => env('VOICE_STREAM_URL', $voiceLocalOnly ? 'ws://127.0.0.1:6002' : 'wss://voice-typing-r5r7.onrender.com'),
        'token_secret' => env('FARAST_VOICE_TOKEN', env('FARAST_VOICE_ASR_TOKEN', '')),
        // Legacy local gateway authentication, retained only for optional local development.
        'gateway_secret' => env('VOICE_GATEWAY_SECRET'),
        'health_url' => env('VOICE_STREAM_HEALTH_URL', $voiceLocalOnly ? 'http://127.0.0.1:6002/health' : ''),
    ],

    // LiveKit Cloud is opt-in. Credentials are read only from the host secret store.
    'livekit' => [
        'enabled' => filter_var(env('FARAST_LIVEKIT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'url' => env('FARAST_LIVEKIT_URL', ''),
        'api_key' => env('FARAST_LIVEKIT_API_KEY', ''),
        'api_secret' => env('FARAST_LIVEKIT_API_SECRET', ''),
        'token_ttl_seconds' => max(60, min(900, (int) env('FARAST_LIVEKIT_TOKEN_TTL_SECONDS', 300))),
        'join_early_minutes' => max(0, min(60, (int) env('FARAST_LIVEKIT_JOIN_EARLY_MINUTES', 15))),
        'join_late_minutes' => max(0, min(120, (int) env('FARAST_LIVEKIT_JOIN_LATE_MINUTES', 30))),
    ],

    'google_speech' => [
        'credentials_file' => env('GOOGLE_SPEECH_CREDENTIALS_FILE', env('GOOGLE_APPLICATION_CREDENTIALS')),
        'project_id' => env('GOOGLE_CLOUD_PROJECT'),
        'enabled' => filter_var(env('GOOGLE_SPEECH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'kavenegar' => [
        'key' => env('KAVENEGAR_API_KEY'),
        'sender' => env('KAVENEGAR_SENDER'),
        // نام قالب OTP در پنل کاوه‌نگار (VerifyLookup)
        'otp_template' => env('KAVENEGAR_OTP_TEMPLATE'),
        // قالب‌های اختیاری رویدادهای پشتیبانی — یا از config/support.php
        'templates' => [
            'ticket_reply' => env('KAVENEGAR_TPL_TICKET_REPLY'),
            'ticket_closed' => env('KAVENEGAR_TPL_TICKET_CLOSED'),
            'ticket_assigned' => env('KAVENEGAR_TPL_TICKET_ASSIGNED'),
            'ticket_created_staff' => env('KAVENEGAR_TPL_TICKET_CREATED_STAFF'),
            'ticket_customer_reply' => env('KAVENEGAR_TPL_TICKET_CUSTOMER_REPLY'),
            'ticket_sla_warning' => env('KAVENEGAR_TPL_SLA_WARNING'),
            'ticket_sla_breach' => env('KAVENEGAR_TPL_SLA_BREACH'),
        ],
    ],

 ];
