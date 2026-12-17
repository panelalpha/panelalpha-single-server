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
     * The plan the visitor's sign-up is for. The host calls it on every redirect
     * request, before the provider page opens. Reads what the register page
     * sent (the `plan_id` query value), throws a `ValidationException` for a
     * value the edition refuses and returns the plan id, or null. Writes
     * nothing: the host keeps the id for the callback.
     */
    public function signUpPlan(Request $request): ?int;

    /**
     * Create the user. Called only after {@see find()} answered
     * {@see SocialUserResolution::REGISTER}. Sends the welcome mail and starts
     * the trial where the edition has them. Does not sign the user in.
     * `$planId` is what {@see signUpPlan()} returned for this browser; the
     * edition checks it again.
     */
    public function register(Request $request, SocialIdentity $identity, ?int $planId = null): PanelUser;

    /**
     * Called after the user is signed in and before the provider link is
     * written.
     */
    public function signedIn(PanelUser $user, SocialIdentity $identity): void;
}
