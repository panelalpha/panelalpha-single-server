<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The Atarim integration settings the collaboration link needs, bound by the
 * host from its `settings` table (`atarim-enabled`, `atarim-link`).
 *
 * $referralLink is stored as configured ('' when unset); its last query
 * parameter is the referral id.
 */
final readonly class AtarimSettings
{
    public function __construct(
        public bool $enabled,
        public string $referralLink,
    ) {}
}
