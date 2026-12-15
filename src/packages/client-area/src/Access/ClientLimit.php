<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\ClientAccounts;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;

/**
 * How many client accounts a panel may have: any number with
 * {@see PlanFeature::MULTIPLE_CLIENTS}, else one, the owner's (made by the
 * first-run setup or the Admin Area's wizard). On such a panel sign-up is
 * always closed ({@see self::ensureSignUp()}) and every other way to add an
 * account works only while none exists ({@see self::ensureAnother()}).
 * Every route that creates a client asks here.
 */
final class ClientLimit
{
    public function __construct(
        private readonly PlanFeatures $features,
        private readonly ClientAccounts $accounts,
    ) {}

    public function multipleClients(): bool
    {
        return $this->features->has(PlanFeature::MULTIPLE_CLIENTS);
    }

    /**
     * Whether visitors may sign up for an account of their own.
     */
    public function signUpOpen(): bool
    {
        return $this->multipleClients();
    }

    /**
     * Whether one more account may be made now.
     */
    public function allowsAnother(): bool
    {
        return $this->multipleClients() || ! $this->accounts->exist();
    }

    /**
     * @throws ClientLimitReached
     */
    public function ensureSignUp(): void
    {
        if (! $this->signUpOpen()) {
            throw new ClientLimitReached;
        }
    }

    /**
     * @throws ClientLimitReached
     */
    public function ensureAnother(): void
    {
        if (! $this->allowsAnother()) {
            throw new ClientLimitReached;
        }
    }
}
