<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Who a social provider says the visitor is, as plain values. The host builds
 * it from the provider's answer, so a package never needs Socialite.
 */
final readonly class SocialIdentity
{
    /**
     * @param  string  $provider  the Client Area slug (for example `linkedin`)
     * @param  string  $providerId  the provider's user id, never empty
     * @param  string|null  $email  trimmed, or null when the provider sent none
     * @param  bool  $emailVerified  the provider vouches that the address is confirmed
     * @param  string|null  $name  the provider's display name
     */
    public function __construct(
        public string $provider,
        public string $providerId,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
    ) {}
}
