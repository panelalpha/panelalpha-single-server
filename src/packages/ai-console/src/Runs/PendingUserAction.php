<?php

namespace PanelAlpha\AiConsole\Runs;

use RuntimeException;

/**
 * A turn of a user who must first change their password or set up the
 * forced 2FA ({@see \PanelAlpha\ClientArea\Contracts\UserActionGate}): it
 * fails with the gate's message, which the console shows as the turn's
 * error ({@see ConsoleTurns::errorMessage()}).
 */
final class PendingUserAction extends RuntimeException {}
