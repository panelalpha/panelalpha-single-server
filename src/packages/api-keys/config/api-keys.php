<?php

return [
    /*
    | The Sanctum token model of the application: `ApiKey` or a subclass.
    */
    'model' => PanelAlpha\ApiKeys\ApiKey::class,

    /*
    | The prefix of the API's routes, left out of an operation's key: a call
    | of `GET /api/projects/{username}` is the operation `GET /projects/{username}`.
    */
    'route_prefix' => 'api',

    /*
    | `last_used_at` is written at most this often per key.
    */
    'last_used_granularity_seconds' => 60,
];
