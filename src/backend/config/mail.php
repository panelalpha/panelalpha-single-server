<?php

// The Engine hands every project the address of the mail server on its host
// (PA_SMTP_HOST / PA_SMTP_PORT); the entrypoint renders both into backend/.env,
// which is all php-fpm sees. Without it the panel keeps the host's mailer -
// `log` - and sends nothing.
$relayHost = (string) env('PA_SMTP_HOST');
// Both mailers say EHLO with the panel's own host, never the container's name.
$ehloDomain = env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST));

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => $relayHost !== '' ? 'relay' : env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => $ehloDomain,
        ],

        // The mail server on the Engine's host: the hop never leaves the
        // server, so it needs no credentials and no TLS. The transport and the
        // sender on top of it - no-reply at the panel's host, as the server
        // name - are set when the mailer is resolved (App\Mail\EngineMailRelay,
        // in every edition).
        'relay' => [
            'transport' => 'engine-relay',
            'scheme' => null,
            'url' => null,
            'host' => $relayHost,
            'port' => env('PA_SMTP_PORT', 25),
            'username' => null,
            'password' => null,
            'timeout' => null,
            'local_domain' => $ehloDomain,
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        // Without a mail server the panel logs who a message was for and its
        // subject only (App\Mail\LogSummaryTransport); MAIL_LOG_BODIES=true
        // logs whole messages, as Laravel does, for development.
        'log' => [
            'transport' => env('MAIL_LOG_BODIES', false) ? 'log' : 'log-summary',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
