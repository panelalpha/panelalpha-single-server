<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\LicenceKeyCheck;

/**
 * Community and source builds: no licence server to ask.
 */
final class NoLicenceKeyCheck implements LicenceKeyCheck
{
    public function check(string $key): array
    {
        return ['refusal' => null, 'warning' => null];
    }
}
