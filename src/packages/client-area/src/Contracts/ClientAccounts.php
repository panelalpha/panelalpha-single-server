<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The client accounts that hold a panel's place when its plan allows one
 * client ({@see \PanelAlpha\ClientArea\Access\ClientLimit}). Community counts
 * every user it has; the paid Admin Area leaves out the archived users and the
 * resellers' sub-users, which it counts under their reseller.
 */
interface ClientAccounts
{
    /**
     * Whether at least one such account exists. Reads storage.
     *
     * @phpstan-impure
     */
    public function exist(): bool;
}
