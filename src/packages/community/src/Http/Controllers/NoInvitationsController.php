<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

/**
 * `POST /accept-invitation` on a panel without invitations (project sharing
 * is the paid edition's, `edition-pro.accept_invitation`). The Client Area's
 * `/accept-invite` page asks on every panel, so this answers what the paid
 * route answers for an unknown invitation (422) instead of a 404 the browser
 * logs as an error.
 */
final class NoInvitationsController extends Controller
{
    public const string INVALID = 'Invalid request';

    /**
     * @throws ValidationException always
     */
    public function __invoke(): never
    {
        throw ValidationException::withMessages([self::INVALID]);
    }
}
