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

    // Structured product databases looked up by code before and beside web
    // search. Open Icecat is free for sponsoring brands (attribution "Specs
    // Icecat" where its data is shown; no AI training use).
    'icecat' => [
        'username' => env('ICECAT_USERNAME'),
        'url' => env('ICECAT_URL', 'https://live.icecat.biz/api/'),
        // The catalogue's own site: a page of it that the research finds by name is
        // read through the API by the number in its address, never fetched.
        'site' => env('ICECAT_SITE', 'icecat.biz'),
    ],

    'upcitemdb' => [
        'url' => env('UPCITEMDB_URL', 'https://api.upcitemdb.com/prod/trial/lookup'),
        'daily_limit' => (int) env('UPCITEMDB_DAILY_LIMIT', 90),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'proxy_url' => env('TELEGRAM_PROXY_URL'),
        'allowed_user_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TELEGRAM_ALLOWED_USER_IDS', '')),
        ))),
    ],

    // Where a Linux server reads its charger and battery (WatchServerPower). Missing on Windows and desktops: nothing is watched.
    'server_power' => [
        'path' => env('SERVER_POWER_SUPPLY_PATH', '/sys/class/power_supply'),
    ],

    'product_research' => [
        'provider' => 'openai',
        'model' => env('AI_PRODUCT_RESEARCH_MODEL', 'gpt-5.4'),
    ],

    'product_image_vision' => [
        'provider' => 'openai',
        'model' => env('AI_PRODUCT_IMAGE_VISION_MODEL', 'gpt-5.4-mini'),
        'timeout' => (int) env('AI_PRODUCT_IMAGE_VISION_TIMEOUT', 45),
    ],

    'image_upscale' => [
        'provider' => 'openai',
        'model' => env('AI_IMAGE_UPSCALE_MODEL', 'gpt-image-2'),
        'timeout' => (int) env('AI_IMAGE_UPSCALE_TIMEOUT', 90),
    ],

    'product_image_discovery' => [
        'provider' => 'openai',
        'model' => env('AI_PRODUCT_IMAGE_DISCOVERY_MODEL', 'gpt-5.4'),
        'timeout' => (int) env('AI_PRODUCT_IMAGE_DISCOVERY_TIMEOUT', 75),
    ],

    'product_source_identity' => [
        'provider' => 'openai',
        'model' => env('AI_PRODUCT_SOURCE_IDENTITY_MODEL', 'gpt-5.4-mini'),
        // Also bounds the photo-applicability check. 14 days to 2026-10-19: median 11s,
        // p90 16s, slowest success 20s - and two calls in #443 cut off at exactly 20s.
        'timeout' => (int) env('AI_PRODUCT_SOURCE_IDENTITY_TIMEOUT', 40),
    ],

    // The keeper of the characteristic dictionary: one short answer per approved card with
    // characteristics the dictionary does not know, and the audit of the whole dictionary.
    // An approval waits for the keeper inside a web request, which Windows cuts at 30 seconds
    // of wall time: past this timeout the card is written as before the keeper.
    'attribute_dictionary' => [
        'provider' => 'openai',
        'model' => env('AI_ATTRIBUTE_DICTIONARY_MODEL', 'gpt-5.4-mini'),
        'timeout' => (int) env('AI_ATTRIBUTE_DICTIONARY_TIMEOUT', 20),
        'audit_timeout' => (int) env('AI_ATTRIBUTE_DICTIONARY_AUDIT_TIMEOUT', 300),
        // The keeper of values answers in the queue after an approval, or to a command.
        'values_timeout' => (int) env('AI_ATTRIBUTE_VALUES_TIMEOUT', 120),
        // The choice of what to propose to a category's form runs in the queue after an approval.
        'form_timeout' => (int) env('AI_ATTRIBUTE_DICTIONARY_FORM_TIMEOUT', 60),
    ],

    'product_specification_reconciliation' => [
        'provider' => 'openai',
        'model' => env('AI_PRODUCT_SPECIFICATION_RECONCILIATION_MODEL', 'gpt-5.4-mini'),
        // Real production runs (2026-09-14, draft #5) hit exactly this
        // ceiling twice in a row - cURL error 28 at ~30000ms/~30016ms, the
        // model still generating when our own client gave up - burning the
        // shared search budget on a guaranteed-empty result instead of
        // actually getting an answer. This call has tools (HasTools, up to
        // MaxSteps(3) round trips, one of which can launch a full
        // Playwright browser session) and a non-trivial structured output
        // (the whole card), closer in shape to product_image_discovery's
        // 75s or product_image_upscale's 90s above than to the
        // tool-free, single-verdict product_source_identity judge's 20s -
        // 30s was never enough for what this call actually does.
        // ProductSearchTimeBudget::timeoutFor() still caps this at however
        // much shared search time actually remains when that is tighter.
        // 14 days to 2026-10-20: median 16s, p90 68s, p95 79s, 18 successes
        // past 80s and 8 calls cut off at 90s (#443, #452) - hence 120s.
        'timeout' => (int) env('AI_PRODUCT_SPECIFICATION_RECONCILIATION_TIMEOUT', 120),
    ],

    // Google searches of the product pipeline, run by Gemini with Grounding with
    // Google Search (decision of 2026-11-27). The model is chosen in «Настройки → AI»;
    // this is its default: Gemini 3.5 Flash-Lite, the documented cost-efficient model
    // with grounding and no announced shutdown (ai.google.dev pricing and deprecations
    // pages, read 2026-11-27). Prices live in config/ai_model_catalog.php.
    'google_search' => [
        'provider' => 'gemini',
        'model' => env('AI_GOOGLE_SEARCH_MODEL', 'gemini-3.5-flash-lite'),
        'timeout' => (int) env('AI_GOOGLE_SEARCH_TIMEOUT', 45),
        // At most this many result links are resolved and handed to the agent per query.
        'max_results' => (int) env('AI_GOOGLE_SEARCH_MAX_RESULTS', 10),
    ],

    'gallery_recipe_training' => [
        'provider' => 'openai',
        'model' => env('AI_GALLERY_RECIPE_TRAINING_MODEL', 'gpt-5.4'),
        'timeout' => (int) env('AI_GALLERY_RECIPE_TRAINING_TIMEOUT', 180),
    ],

    // Learns where one site keeps the larger rendition of its thumbnails when no
    // rendition rule gives one (RenditionRuleLearner): once a day per image host.
    'rendition_rule_learning' => [
        'provider' => 'openai',
        'model' => env('AI_RENDITION_RULE_LEARNING_MODEL', 'gpt-5.4-mini'),
        'timeout' => (int) env('AI_RENDITION_RULE_LEARNING_TIMEOUT', 90),
    ],

    // Looks at a long-running search every few minutes and may end the
    // current page or the photo search early. Its answer is advice: any
    // failure means "continue" and the search goes on unchanged.
    'search_progress_supervisor' => [
        'provider' => 'openai',
        'model' => env('AI_SEARCH_PROGRESS_SUPERVISOR_MODEL', 'gpt-5.4-mini'),
        'timeout' => (int) env('AI_SEARCH_PROGRESS_SUPERVISOR_TIMEOUT', 45),
        'enabled' => (bool) env('AI_SEARCH_PROGRESS_SUPERVISOR_ENABLED', true),
        'after_seconds' => (int) env('AI_SEARCH_PROGRESS_SUPERVISOR_AFTER_SECONDS', 0),
        'after_spent_fraction' => (float) env('AI_SEARCH_PROGRESS_SUPERVISOR_AFTER_SPENT_FRACTION', 0.4),
        // The search's own checkpoints look only when nobody has looked for this long
        // and something happened since; the guardian's minute is the usual look.
        'interval_seconds' => (int) env('AI_SEARCH_PROGRESS_SUPERVISOR_INTERVAL_SECONDS', 90),
    ],

    // Watches open requests from outside the search process (bot:guard).
    'request_guardian' => [
        'enabled' => (bool) env('REQUEST_GUARDIAN_ENABLED', true),
        'queue_notice_after_seconds' => (int) env('REQUEST_GUARDIAN_QUEUE_NOTICE_AFTER', 60),
        // The watcher looks when the search did something since its last look, at most this often...
        'look_after_activity_seconds' => (int) env('REQUEST_GUARDIAN_LOOK_AFTER_ACTIVITY', 60),
        // ...and this often while the search is silent.
        'review_interval_seconds' => (int) env('REQUEST_GUARDIAN_REVIEW_INTERVAL', 180),
        'abandoned_after_seconds' => (int) env('REQUEST_GUARDIAN_ABANDONED_AFTER', 180),
        'hang_after_seconds' => (int) env('REQUEST_GUARDIAN_HANG_AFTER', 600),
        'outside_review_timeout' => (int) env('REQUEST_GUARDIAN_REVIEW_TIMEOUT', 30),
    ],

    'server_assistant' => [
        'provider' => 'openai',
        'model' => env('AI_SERVER_ASSISTANT_MODEL', 'gpt-5.4'),
    ],

    'voice_transcription' => [
        'provider' => 'openai',
        'model' => env('AI_TRANSCRIPTION_MODEL', 'gpt-4o-transcribe'),
        'max_seconds' => (int) env('TELEGRAM_VOICE_MAX_SECONDS', 300),
        'max_bytes' => (int) env('TELEGRAM_VOICE_MAX_BYTES', 20971520),
    ],

    'telegram_photo' => [
        'max_bytes' => (int) env('TELEGRAM_PHOTO_MAX_BYTES', 10485760),
        // When the operator checks a photo's reading before the search, until the
        // admin («Настройки → AI») or the chat sets it: always, unsure or never.
        'reading_check' => env('TELEGRAM_PHOTO_READING_CHECK', 'always'),
    ],

    'ai_usage' => [
        'prices' => [
            'openai' => [
                'gpt-5.4' => [
                    'input_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_INPUT_PER_1M'),
                    'cached_input_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_CACHED_INPUT_PER_1M'),
                    'output_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_OUTPUT_PER_1M'),
                    'reasoning_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_REASONING_PER_1M'),
                ],
                'gpt-5.4-mini' => [
                    'input_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_MINI_INPUT_PER_1M'),
                    'cached_input_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_MINI_CACHED_INPUT_PER_1M'),
                    'output_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_MINI_OUTPUT_PER_1M'),
                    'reasoning_per_million' => env('AI_PRICE_OPENAI_GPT_5_4_MINI_REASONING_PER_1M'),
                ],
                'gpt-4o-transcribe' => [
                    'input_per_million' => env('AI_PRICE_OPENAI_GPT_4O_TRANSCRIBE_INPUT_PER_1M'),
                    'output_per_million' => env('AI_PRICE_OPENAI_GPT_4O_TRANSCRIBE_OUTPUT_PER_1M'),
                ],
            ],
            'deepseek' => [
                'deepseek-v4-flash' => [
                    'input_per_million' => env('AI_PRICE_DEEPSEEK_V4_FLASH_INPUT_PER_1M'),
                    'cached_input_per_million' => env('AI_PRICE_DEEPSEEK_V4_FLASH_CACHED_INPUT_PER_1M'),
                    'output_per_million' => env('AI_PRICE_DEEPSEEK_V4_FLASH_OUTPUT_PER_1M'),
                    'reasoning_per_million' => env('AI_PRICE_DEEPSEEK_V4_FLASH_REASONING_PER_1M'),
                ],
            ],
        ],
    ],

    'admin' => [
        'name' => env('ADMIN_NAME', 'ningredy'),
        'email' => env('ADMIN_EMAIL', 'ningredy@local.test'),
        'password' => env('ADMIN_PASSWORD'),
    ],

];
