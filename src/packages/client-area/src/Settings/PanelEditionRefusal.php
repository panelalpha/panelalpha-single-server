<?php

namespace PanelAlpha\ClientArea\Settings;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A panel edition switch the panel or its Engine refused: answered as
 * `{code, message}` (and the Engine's `errors` on a 422) with its status.
 */
final class PanelEditionRefusal extends RuntimeException
{
    public const string NOT_ON_ENGINE = 'not_on_engine';

    public const string ENGINE_TOO_OLD = 'engine_too_old';

    public const string ENGINE_REFUSED = 'engine_refused';

    public const string ENGINE_UNREACHABLE = 'engine_unreachable';

    public const string ENGINE_FAILED = 'engine_failed';

    public const string ALREADY_ON_EDITION = 'already_on_edition';

    /**
     * @param  string  $reason  a machine-readable code: one of the constants, or the Engine's own on a 409 or 422
     * @param  array<string, list<mixed>>  $errors
     */
    public function __construct(
        public readonly int $status,
        public readonly string $reason,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        $body = ['code' => $this->reason, 'message' => $this->getMessage()];
        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }

        return new JsonResponse($body, $this->status);
    }
}
