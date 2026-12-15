<?php

return [
    'approval' => [
        'always' => 'Every tool call waits for your approval (:tool).',
        'destructive' => ':tool changes or removes something on your project.',
    ],
    // The free PanelAlpha AI's spent limit, a sentence each (`ConsoleTurns::budgetMessage()`).
    'limit' => [
        'used_up' => 'The free PanelAlpha AI limit for this period is used up.',
        'renews' => 'It renews on :date.',
        'ask_admin' => 'Ask the panel\'s administrator for another model provider.',
        'upgrade' => 'Upgrade PanelAlpha for a larger limit, or use your own model provider in AI Console settings.',
        'own_provider' => 'Until then, use your own model provider in AI Console settings.',
    ],
];
