<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user API call the panel refuses before it reaches an Engine, with the
 * status and message the caller gets.
 */
final class UserApiRefusal extends RuntimeException
{
    public const string NOT_AVAILABLE = 'Not available to user tokens.';

    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    public static function forbidden(string $message): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message): self
    {
        return new self(404, $message);
    }

    /**
     * An Engine 4xx as the caller's refusal: the Engine's status with the
     * Client Area's sentence, except a refused panel token, which is the
     * server being unavailable as on the Client Area pages.
     */
    public static function fromEngine(EngineRequestException $e): self
    {
        if (EngineErrors::refusesPanelToken($e)) {
            return new self(503, EngineText::SAFE_UNAVAILABLE);
        }

        return new self($e->engineStatus, EngineErrors::message($e));
    }

    /** The refusal as the caller reads it: a control panel's own words as the client can act on them. */
    public function toResponse(): Response
    {
        return response()->json(['message' => EngineText::forClient($this->getMessage())], $this->status);
    }
}
