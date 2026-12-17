<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use LogicException;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\SocialIdentity;
use PanelAlpha\ClientArea\Contracts\SocialUserResolution;
use PanelAlpha\ClientArea\Contracts\SocialUserResolver;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Community's social login rules: one panel user, never a new one.
 *
 * Only the panel's owner can sign in: the first user (by id), or on a panel
 * moved down from a paid edition the user it marked as the default
 * ({@see FreeEditionAccounts}). A stored `<provider>_id` must equal the provider
 * id; an unlinked one is accepted only when the provider vouches for the user's
 * e-mail (case-insensitive). Everything else is `account_already_exists`.
 */
final class SingleUserSocialResolver implements SocialUserResolver
{
    public function __construct(private readonly FreeEditionAccounts $accounts) {}

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException no user exists
     */
    public function find(SocialIdentity $identity): SocialUserResolution
    {
        // Community is single-user: creating a second user is out of scope, so an
        // empty table answers 404.
        $owner = $this->accounts->ownerId();
        $user = $owner === null ? null : User::query()->find($owner);

        if (! $user instanceof User) {
            abort(404, 'Not found');
        }

        $social = Payload::object($user->getAttribute('social_auth'));
        $linkedId = Payload::string($social[$identity->provider.'_id'] ?? null);

        if ($linkedId !== '') {
            // Only the stored provider identity signs in; a different one would
            // take over the account.
            return $linkedId === $identity->providerId
                ? SocialUserResolution::found($user)
                : SocialUserResolution::accountExists();
        }

        $email = $identity->email;

        if ($email !== null && $identity->emailVerified && strcasecmp($email, (string) $user->email) === 0) {
            return SocialUserResolution::found($user);
        }

        return SocialUserResolution::accountExists();
    }

    public function signUpPlan(Request $request): ?int
    {
        return null;
    }

    public function register(Request $request, SocialIdentity $identity, ?int $planId = null): PanelUser
    {
        throw new LogicException('Community never registers a social user.');
    }

    public function signedIn(PanelUser $user, SocialIdentity $identity): void {}
}
