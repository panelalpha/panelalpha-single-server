<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;

/**
 * A form request that takes the `projects` a token is limited to
 * ({@see UserApiProjectRules}).
 *
 * @mixin FormRequest
 */
trait LimitsToProjects
{
    /**
     * The Engine usernames of the projects the token is limited to; null for none.
     *
     * @return list<string>|null
     */
    public function projects(): ?array
    {
        return UserApiProjectRules::value($this->validated('projects'), $this->panelUser(), app(McpProjectScope::class));
    }

    private function panelUser(): ?PanelUser
    {
        $user = $this->user();

        return $user instanceof PanelUser ? $user : null;
    }
}
