<?php

return [

    'ai' => [
        // Models a team can pick for the task chat. The first is the default.
        'chat_models' => [
            'claude-opus-5-5' => 'Claude Opus 5.5 (best results)',
            'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (about half the cost)',
        ],

        // Small jobs such as naming a task use the cheapest model.
        'small_model' => 'claude-haiku-5-5',

        // Caps what one reply and one task can spend, so a long chat can't run up a surprise bill.
        'max_reply_tokens' => (int) env('PILOT_MAX_REPLY_TOKENS', 8000),
        'max_edit_tokens' => (int) env('PILOT_MAX_EDIT_TOKENS', 16000),
        'task_token_limit' => (int) env('PILOT_TASK_TOKEN_LIMIT', 2000000),

        // US dollars per million tokens, used only for Pilot's own spend estimates.
        // Prices change: check https://platform.claude.com/docs/en/about-claude/pricing and edit here.
        'prices' => [
            'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
        ],
    ],

    // Shown on the public privacy page. Self-hosters should set their own: the operator is whoever runs this installation.
    'privacy' => [
        'operator' => env('PILOT_OPERATOR_NAME'),
        'contact' => env('PILOT_PRIVACY_EMAIL'),
        'hosting' => env('PILOT_HOSTING_DESCRIPTION'),
    ],

];
