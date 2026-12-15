<?php

/*
| AI Console (package `panelalpha/ai-console`). The provider settings are read
| from the panel settings first (`settings:set ai-console-*`), then from these
| env names; the API key is stored encrypted.
*/
return [
    /*
    | Whether this release offers the console at all. Off, it is as if the
    | edition left the package out: `/home` says off, the Client Area and the
    | Admin Area show none of it and every `/api/ai-console` route answers 404,
    | whatever `enabled` or the stored switch say. The data stays for later.
    */
    'available' => (bool) env('AI_CONSOLE_AVAILABLE', false),

    'enabled' => (bool) env('AI_CONSOLE_ENABLED', true),

    /*
    | The model the agent talks to. `driver` is a laravel/ai driver (anthropic,
    | openai, openai-compatible, gemini, mistral, ollama, openrouter, deepseek,
    | xai, groq, azure). The console registers it as the laravel/ai provider
    | `ai-console`, so the host's own `ai.providers` stay untouched.
    |
    | `panelalpha` is the free PanelAlpha AI: a paired panel gets its key, the
    | gateway URL and the models from the PanelAlpha Hub (`url` and `key` are
    | then not used; `model` must be one the Hub offers, else its default).
    */
    'provider' => [
        'driver' => env('AI_CONSOLE_DRIVER'),
        'url' => env('AI_CONSOLE_URL'),
        'key' => env('AI_CONSOLE_API_KEY'),
        'model' => env('AI_CONSOLE_MODEL'),
        // The cheaper model compaction may use; empty uses `model`.
        'compaction_model' => env('AI_CONSOLE_COMPACTION_MODEL'),
    ],

    // Model round trips a single turn may take (each tool call is one).
    'max_steps' => (int) env('AI_CONSOLE_MAX_STEPS', 100),

    // Output tokens one model request may answer (0: the provider's default). The free
    // PanelAlpha AI is capped further by the Hub's limits (ConsoleProvider::maxTokens()).
    'max_tokens' => (int) env('AI_CONSOLE_MAX_TOKENS', 0),

    // Seconds one model request may take.
    'timeout' => (int) env('AI_CONSOLE_TIMEOUT', 300),

    // Send the model the images its tools answer with (a site preview's screenshot), as the
    // user sees them. The panel setting `ai-console-vision` wins. Off for a text-only model.
    'vision' => (bool) env('AI_CONSOLE_VISION', true),

    // Where the turns run: a turn with many tool calls takes minutes, so the
    // long worker (`database-long`, queue `long`, 1800 s) runs it.
    'queue' => [
        'connection' => env('AI_CONSOLE_QUEUE_CONNECTION', 'database-long'),
        'name' => env('AI_CONSOLE_QUEUE', 'long'),
    ],

    // Minutes after which a turn that never finished (a killed worker) is shown as failed.
    'stale_after_minutes' => 35,

    // The Connect AI MCP key the console mints for each user (shown in Connect AI).
    'token_name' => 'AI Console',

    /*
    | Automatic compaction (laravel/ai#669). After each model answer the console
    | reads the context size the provider reported (input + output tokens of the
    | newest step). Once it reaches `threshold` of `context_window`, the older
    | turns are sent to the model to be summarised; the summary replaces them in
    | the instructions. It runs before a turn (from the last answer's size) and
    | between the steps of a long turn.
    */
    'compaction' => [
        'enabled' => (bool) env('AI_CONSOLE_COMPACTION', true),
        'context_window' => (int) env('AI_CONSOLE_CONTEXT_WINDOW', 128000),
        'threshold' => (float) env('AI_CONSOLE_COMPACTION_THRESHOLD', 0.75),
        // Stored turns kept verbatim after a compaction between turns.
        'keep_turns' => 2,
        // Steps of a running turn kept verbatim after a compaction inside it.
        'keep_steps' => 2,
        // The longest transcript sent to the summariser, and the longest tool result in it.
        'max_transcript_chars' => 400000,
        'tool_result_chars' => 4000,
    ],

    /*
    | Which tool calls wait for the user's Approve: `destructive` (the tool's
    | destructiveHint, or a name matching a pattern), `always` or `never`. The
    | user may allow a tool for one conversation from its approval card; a tool
    | whose name matches a `never_grant` pattern (as whole words) always asks.
    */
    'approvals' => [
        'mode' => env('AI_CONSOLE_APPROVALS', 'destructive'),
        'patterns' => [
            'delete', 'remove', 'destroy', 'drop', 'purge', 'wipe', 'reset',
            'restore', 'suspend', 'unsuspend', 'revoke', 'rebuild', 'revert',
            'rollback', 'push', 'stop', 'restart', 'cancel', 'change_branch',
            'pull', 'publish', 'sync',
        ],
        'never_grant' => [
            'delete', 'remove', 'destroy', 'drop', 'purge', 'wipe', 'restore', 'revoke',
        ],
    ],

    /*
    | Skills (laravel/ai `HasSkills`): directories holding one `<name>/SKILL.md`
    | per skill. A skill of the same name overrides, from lowest to highest:
    | the bundled ones (`bundled`, the offline fallback) < the ones synced from
    | PanelAlpha's GitHub repository (`remote`) < the operator's own (`paths`,
    | in order).
    */
    'skills' => [
        'bundled' => dirname(__DIR__).'/resources/skills',

        'paths' => array_values(array_filter([
            // The operator's own skills (`vendor:publish --tag=ai-console-skills` copies the bundled ones there).
            storage_path('app/ai-console/skills'),
            env('AI_CONSOLE_SKILLS_PATH'),
        ])),

        /*
        | `ai-console:skills:sync` downloads `<path>/<name>/SKILL.md` from the
        | branch `ref` of this public GitHub repository when the branch moved
        | (on `schedule`, a cron expression; empty: hourly at a minute of this
        | panel's own) and keeps the previous set when anything fails. The
        | panel setting `ai-console-skills-remote` (Settings > AI Console)
        | wins over `enabled`. It reads the branch as it is: no signature check.
        */
        'remote' => [
            'enabled' => (bool) env('AI_CONSOLE_SKILLS_REMOTE', true),
            'repository' => env('AI_CONSOLE_SKILLS_REPOSITORY', 'panelalpha/agent-skills'),
            'ref' => env('AI_CONSOLE_SKILLS_REF', 'main'),
            'path' => env('AI_CONSOLE_SKILLS_REMOTE_PATH', 'panel/skills'),
            'schedule' => env('AI_CONSOLE_SKILLS_SCHEDULE'),
            // Optional: a GitHub token raises the API rate limit (60 an hour per address without one) or reads a private fork.
            'token' => env('AI_CONSOLE_SKILLS_GITHUB_TOKEN'),
            'storage' => storage_path('app/ai-console/skills-remote'),
        ],
    ],
];
