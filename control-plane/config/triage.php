<?php

return [
    'stream' => [
        'connection' => env('TRIAGE_REDIS_CONNECTION', 'streams'),
        'key' => env('TRIAGE_STREAM_KEY', 'incident:anomalies'),
        'group' => env('TRIAGE_CONSUMER_GROUP', 'triage-workers'),
        'queue' => env('TRIAGE_QUEUE', 'triage'),
    ],

    'llm' => [
        'driver' => env('LLM_DRIVER', 'ollama'),
        'embed_driver' => env('LLM_EMBED_DRIVER'),
        'embedding_dimensions' => (int) env('TRIAGE_EMBEDDING_DIMENSIONS', 768),
        'timeout' => (int) env('LLM_TIMEOUT', 120),

        'drivers' => [
            'ollama' => [
                'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434'),
                'api_key' => env('OLLAMA_API_KEY'),
                'chat_model' => env('OLLAMA_CHAT_MODEL', 'qwen2.5-coder'),
                'embed_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
            ],
            'openai' => [
                'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
                'api_key' => env('OPENAI_API_KEY'),
                'chat_model' => env('OPENAI_CHAT_MODEL', 'gpt-4o-mini'),
                'embed_model' => env('OPENAI_EMBED_MODEL', 'text-embedding-3-small'),
            ],
            'anthropic' => [
                'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
                'api_key' => env('ANTHROPIC_API_KEY'),
                'chat_model' => env('ANTHROPIC_CHAT_MODEL', 'claude-sonnet-4-20250514'),
                'embed_model' => null,
            ],
            'gemini' => [
                'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
                'api_key' => env('GEMINI_API_KEY'),
                'chat_model' => env('GEMINI_CHAT_MODEL', 'gemini-2.5-flash'),
                'embed_model' => env('GEMINI_EMBED_MODEL', 'text-embedding-004'),
            ],
        ],
    ],

    'budgets' => [
        'episode_max_tokens' => (int) env('TRIAGE_EPISODE_TOKEN_BUDGET', 15000),
        'episode_ttl_seconds' => 86400,
        'daily_max_tokens' => (int) env('TRIAGE_DAILY_TOKEN_BUDGET', 250000),
        'daily_ttl_seconds' => 172800,
    ],

    'sandbox' => [
        'repo_path' => env('TRIAGE_SANDBOX_REPO_PATH'),
        'test_cmd' => env('TRIAGE_SANDBOX_TEST_CMD'),
        'timeout' => (int) env('TRIAGE_SANDBOX_TIMEOUT', 120),
    ],

    'webhooks' => [
        'git_secret' => env('TRIAGE_GIT_WEBHOOK_SECRET'),
    ],
];
