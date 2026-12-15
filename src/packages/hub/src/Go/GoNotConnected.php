<?php

namespace PanelAlpha\Hub\Go;

use RuntimeException;

/**
 * The panel is not paired with PanelAlpha Hub (or the Hub forgot the pairing)
 * and has no licence key the Hub gives a token for, so it has no token for
 * PanelAlpha Go.
 */
final class GoNotConnected extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Connect to PanelAlpha Hub to install apps from PanelAlpha GO!');
    }
}
