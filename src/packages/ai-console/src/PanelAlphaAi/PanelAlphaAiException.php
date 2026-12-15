<?php

namespace PanelAlpha\AiConsole\PanelAlphaAi;

use PanelAlpha\ClientArea\Support\DemoMode;
use RuntimeException;
use Throwable;

/**
 * The PanelAlpha AI key could not be had. `status` is what the console's API
 * answers (409 not paired, 403 not eligible or a demo panel, 429 the Hub's limit, 503 the Hub
 * down or answering nonsense) and `error` its code; the message is shown to
 * the user as it is.
 */
final class PanelAlphaAiException extends RuntimeException
{
    public const string NOT_CONNECTED = 'hub_not_connected';

    public const string NOT_ELIGIBLE = 'not_eligible';

    public const string TERMS = 'terms_not_accepted';

    public const string RATE_LIMITED = 'rate_limited';

    public const string UNAVAILABLE = 'ai_unavailable';

    public const string DEMO = 'demo_mode';

    public function __construct(string $message, public readonly int $status, public readonly string $error, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function notConnected(): self
    {
        return new self('Connect this panel to PanelAlpha to use the free PanelAlpha AI.', 409, self::NOT_CONNECTED);
    }

    /** A demo panel asks the Hub for nothing ({@see DemoMode}). */
    public static function demo(): self
    {
        return new self(DemoMode::message(), 403, self::DEMO);
    }

    public static function terms(): self
    {
        return new self('Accept the PanelAlpha AI terms in the AI Console settings first.', 409, self::TERMS);
    }

    /**
     * @return array{message: string, error: string}
     */
    public function body(): array
    {
        return ['message' => $this->getMessage(), 'error' => $this->error];
    }
}
