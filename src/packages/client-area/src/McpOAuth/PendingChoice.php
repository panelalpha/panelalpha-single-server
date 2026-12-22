<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Contracts\Session\Session;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * What the user allows a client on the consent page, kept in the session with
 * the request it answers until that request is approved: only then does it
 * replace what the client had before ({@see McpOAuthTokens::choose()}). A
 * denied, failed or abandoned request leaves a working connection as it is.
 */
final readonly class PendingChoice
{
    private const string SESSION_KEY = 'mcp-oauth.choice';

    /**
     * @param  list<string>|null  $projects  null: every project, new ones included
     * @param  list<string>|null  $commands  null: every tool
     * @param  list<string>|null  $areas  the areas picked
     */
    public function __construct(
        public ?array $projects,
        public ?array $commands,
        public string $access,
        public ?array $areas,
    ) {}

    /** @param  string  $authToken  Passport's token of the request the choice is for */
    public function keep(Session $session, string $authToken): void
    {
        $session->put(self::SESSION_KEY, ['auth_token' => $authToken, ...get_object_vars($this)]);
    }

    /** The choice saved for this request; null when there is none. */
    public static function for(Session $session, string $authToken): ?self
    {
        $kept = Payload::object($session->get(self::SESSION_KEY));
        if ($kept === [] || ! hash_equals($authToken, Payload::string($kept['auth_token'] ?? null))) {
            return null;
        }

        return new self(
            self::names($kept['projects'] ?? null),
            self::names($kept['commands'] ?? null),
            Payload::string($kept['access'] ?? null),
            self::names($kept['areas'] ?? null),
        );
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** @return list<string>|null */
    private static function names(mixed $value): ?array
    {
        return $value === null ? null : Payload::strings($value);
    }
}
