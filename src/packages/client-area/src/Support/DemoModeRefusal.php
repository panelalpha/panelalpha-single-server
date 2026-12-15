<?php

namespace PanelAlpha\ClientArea\Support;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

/**
 * What a demo panel does not do ({@see DemoMode}): a 403 `{message}` with the
 * demo's refusal, so a caller that turns a 403 into its own text (no
 * privilege) can tell this one apart.
 */
final class DemoModeRefusal extends AccessDeniedHttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(DemoMode::message(), $previous);
    }
}
