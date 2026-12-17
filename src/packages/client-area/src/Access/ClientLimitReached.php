<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A new client account refused because the plan allows one
 * ({@see ClientLimit}). A 409 with its own `error_type`: the request conflicts
 * with the panel's one account, which is not a missing permission (a 403 in
 * the Admin Area means the admin may not), and an API or MCP caller can tell
 * it from a validation error. The text names no plan to buy.
 */
final class ClientLimitReached extends RuntimeException
{
    public const string ERROR_TYPE = 'single_user_panel';

    public const string MESSAGE = 'This panel has one user account. Another account cannot be created.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => self::MESSAGE,
            'error_type' => self::ERROR_TYPE,
            // The shape the Client Area's forms read a refusal from.
            'errors' => [[self::MESSAGE]],
        ], 409);
    }

    /**
     * An expected refusal of the request, not a failure of the panel: true
     * marks it handled, false would make Laravel log it with its trace.
     */
    public function report(): bool
    {
        return true;
    }
}
