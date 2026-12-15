<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Http\Request;

/**
 * Which panel user a social provider identity belongs to. The host keeps the
 * OAuth round trip, the 2FA refusal, the sign-in and the link write; the
 * edition decides who the user is, or whether to create one. Community allows
 * one user and never registers.
 */
interface SocialUserResolver
{
    /**
     * Find the user for the identity. Writes nothing.
     */
    public function find(SocialIdentity $identity): SocialUserResolution;

    /**
     * Create the user. Called only after {@see find()} answered
     * {@see SocialUserResolution::REGISTER}. Sends the welcome mail and starts
     * the trial where the edition has them. Does not sign the user in.
     */
    public function register(Request $request, SocialIdentity $identity): PanelUser;

    /**
     * Called after the user is signed in and before the provider link is
     * written.
     */
    public function signedIn(PanelUser $user, SocialIdentity $identity): void;
}
