<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * The default {@see UserApiPolicy}: REST and MCP for the owner of the
 * Community panel (whose own switches are its {@see \PanelAlpha\ClientArea\Contracts\UserApiGate}),
 * nothing for anyone else until a paid edition binds its policy.
 */
final class CommunityOwnerApiPolicy implements UserApiPolicy
{
    public function __construct(private readonly CommunityPanel $community) {}

    public function enabled(PanelUser $user, string $kind): bool
    {
        return in_array($kind, UserApiKind::ALL, true) && $this->community->active();
    }

    /**
     * The Community panel has no admin switch for its keys (its own switches are
     * the {@see \PanelAlpha\ClientArea\Contracts\UserApiGate}): an inactive panel
     * is the only reason here.
     */
    public function refusal(PanelUser $user, string $kind): ?string
    {
        if ($this->enabled($user, $kind)) {
            return null;
        }

        return $kind === UserApiKind::MCP
            ? 'MCP is not available to this account.'
            : 'The REST API is not available to this account.';
    }

    public function enabledForProject(PanelUser $user, Application $application, string $kind): bool
    {
        return $this->enabled($user, $kind);
    }

    public function enabledForService(PanelUser $user, int $serviceId, string $kind): bool
    {
        return $this->enabled($user, $kind);
    }

    public function active(PanelUser $user): bool
    {
        return true;
    }
}
