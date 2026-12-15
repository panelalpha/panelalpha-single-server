<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The billing and sign-up flags of `/home`'s `app` block (`billing_enabled`,
 * `registration_enabled`, the sign-up terms and reCAPTCHA site key). Community
 * has no billing and no sign-up.
 */
interface HomeBillingFlags
{
    /**
     * @return array{billing_enabled: bool, registration_enabled: bool, registration_tos: string|null, recaptcha_site_key: string|null, from_control_panel_registration: array{tos: string|null}}
     */
    public function flags(): array;
}
