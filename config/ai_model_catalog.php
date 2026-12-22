<?php

/*
|--------------------------------------------------------------------------
| AI model catalog and standard API prices
|--------------------------------------------------------------------------
|
| Prices are USD per 1,000,000 text tokens for the standard service tier.
| Update this catalog from the official model pages linked below. The model
| selector and usage calculator intentionally share this single source.
|
*/

return [
    'pricing_checked_at' => '2026-07-25',

    'providers' => [
        'openai' => [
            'label' => 'OpenAI',
            'models' => [
                'gpt-5.4' => ['label' => 'GPT-5.4', 'input_per_million' => 2.50, 'cached_input_per_million' => 0.25, 'output_per_million' => 15.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5.4'],
                'gpt-5.4-mini' => ['label' => 'GPT-5.4 mini', 'input_per_million' => 0.75, 'cached_input_per_million' => 0.075, 'output_per_million' => 4.50, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5.4-mini'],
                'gpt-5.4-nano' => ['label' => 'GPT-5.4 nano', 'input_per_million' => 0.20, 'cached_input_per_million' => 0.02, 'output_per_million' => 1.25, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5.4-nano'],
                'gpt-5.1' => ['label' => 'GPT-5.1', 'input_per_million' => 1.25, 'cached_input_per_million' => 0.125, 'output_per_million' => 10.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5.1'],
                'gpt-5' => ['label' => 'GPT-5', 'input_per_million' => 1.25, 'cached_input_per_million' => 0.125, 'output_per_million' => 10.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5'],
                'gpt-5-mini' => ['label' => 'GPT-5 mini', 'input_per_million' => 0.25, 'cached_input_per_million' => 0.025, 'output_per_million' => 2.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5-mini'],
                'gpt-5-nano' => ['label' => 'GPT-5 nano', 'input_per_million' => 0.05, 'cached_input_per_million' => 0.005, 'output_per_million' => 0.40, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-5-nano'],
                'gpt-4.1' => ['label' => 'GPT-4.1', 'input_per_million' => 2.00, 'cached_input_per_million' => 0.50, 'output_per_million' => 8.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-4.1'],
                'gpt-4.1-mini' => ['label' => 'GPT-4.1 mini', 'input_per_million' => 0.40, 'cached_input_per_million' => 0.10, 'output_per_million' => 1.60, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-4.1-mini'],
                'gpt-4.1-nano' => ['label' => 'GPT-4.1 nano', 'input_per_million' => 0.10, 'cached_input_per_million' => 0.025, 'output_per_million' => 0.40, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-4.1-nano'],
                'gpt-4o' => ['label' => 'GPT-4o', 'input_per_million' => 2.50, 'cached_input_per_million' => 1.25, 'output_per_million' => 10.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-4o'],
                'gpt-4o-mini' => ['label' => 'GPT-4o mini', 'input_per_million' => 0.15, 'cached_input_per_million' => 0.075, 'output_per_million' => 0.60, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-4o-mini'],
                'o3' => ['label' => 'o3', 'input_per_million' => 2.00, 'cached_input_per_million' => 0.50, 'output_per_million' => 8.00, 'source_url' => 'https://developers.openai.com/api/docs/models/o3'],
                'o4-mini' => ['label' => 'o4-mini', 'input_per_million' => 1.10, 'cached_input_per_million' => 0.275, 'output_per_million' => 4.40, 'source_url' => 'https://developers.openai.com/api/docs/models/o4-mini'],
                // Standard tier, short context, from developers.openai.com/api/docs/pricing on 2026-09-27.
                // Long context and cache writes are priced separately there and are not modelled here.
                'gpt-6-astra' => ['label' => 'GPT-6 Astra', 'input_per_million' => 10.00, 'cached_input_per_million' => 1.00, 'output_per_million' => 50.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-6-astra', 'pricing_checked_at' => '2026-09-27'],
                'gpt-6-sol' => ['label' => 'GPT-6 Sol', 'input_per_million' => 2.00, 'cached_input_per_million' => 0.20, 'output_per_million' => 10.00, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-6-sol', 'pricing_checked_at' => '2026-09-27'],
                'gpt-6-luna' => ['label' => 'GPT-6 Luna', 'input_per_million' => 0.10, 'cached_input_per_million' => 0.01, 'output_per_million' => 0.50, 'source_url' => 'https://developers.openai.com/api/docs/models/gpt-6-luna', 'pricing_checked_at' => '2026-09-27'],
            ],
        ],
        'deepseek' => [
            'label' => 'DeepSeek',
            'models' => [
                'deepseek-v4-flash' => ['label' => 'DeepSeek V4 Flash', 'input_per_million' => 0.14, 'cached_input_per_million' => 0.0028, 'output_per_million' => 0.28, 'source_url' => 'https://api-docs.deepseek.com/quick_start/pricing'],
            ],
        ],
        // Gemini runs only the Google search of the product pipeline (decision of 2026-11-27).
        // Paid tier, Standard, text input, from ai.google.dev/gemini-api/docs/pricing on 2026-11-27.
        // Output includes thinking tokens. search_per_thousand is the Grounding with Google Search
        // charge per 1,000 search_unit: Gemini 3 and newer bill each search query the model runs,
        // 2.5 bills each grounded prompt. The free allowance (5,000 queries a month shared by the
        // Gemini 3+ models, or 1,500 prompts a day for 2.5) is not subtracted: the journal shows the
        // list price, an upper bound of the bill. Change a price here when the page changes.
        'gemini' => [
            'label' => 'Google Gemini',
            'models' => [
                'gemini-3.5-flash-lite' => ['label' => 'Gemini 3.5 Flash-Lite', 'input_per_million' => 0.30, 'cached_input_per_million' => 0.03, 'output_per_million' => 2.50,
                    'search_per_thousand' => 14.00, 'search_unit' => 'query', 'source_url' => 'https://ai.google.dev/gemini-api/docs/pricing', 'pricing_checked_at' => '2026-11-27'],
                'gemini-3.1-flash-lite' => ['label' => 'Gemini 3.1 Flash-Lite', 'input_per_million' => 0.25, 'cached_input_per_million' => 0.025, 'output_per_million' => 1.50,
                    'search_per_thousand' => 14.00, 'search_unit' => 'query', 'source_url' => 'https://ai.google.dev/gemini-api/docs/pricing', 'pricing_checked_at' => '2026-11-27'],
                // `from`: prices announced ahead on the same page, by the day they start to hold.
                'gemini-3.6-flash' => ['label' => 'Gemini 3.6 Flash', 'input_per_million' => 0.75, 'cached_input_per_million' => 0.075, 'output_per_million' => 3.75,
                    'search_per_thousand' => 14.00, 'search_unit' => 'query', 'source_url' => 'https://ai.google.dev/gemini-api/docs/pricing', 'pricing_checked_at' => '2026-12-22',
                    'from' => ['2027-01-01' => ['input_per_million' => 1.50, 'cached_input_per_million' => 0.15, 'output_per_million' => 7.50]]],
                'gemini-2.5-flash-lite' => ['label' => 'Gemini 2.5 Flash-Lite', 'input_per_million' => 0.10, 'cached_input_per_million' => 0.01, 'output_per_million' => 0.40,
                    'search_per_thousand' => 35.00, 'search_unit' => 'prompt', 'source_url' => 'https://ai.google.dev/gemini-api/docs/pricing', 'pricing_checked_at' => '2026-11-27'],
            ],
        ],
    ],
];
