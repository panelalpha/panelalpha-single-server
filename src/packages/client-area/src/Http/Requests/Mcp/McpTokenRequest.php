<?php

namespace PanelAlpha\ClientArea\Http\Requests\Mcp;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ApiKeys\ExpiresIn;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;
use PanelAlpha\ClientArea\Http\Requests\UserApi\LimitsToProjects;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiProjectRules;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * POST /mcp-tokens – the old `McpTokenController@store` rule,
 * plus the MCP tools to limit the token to (null or left out: every tool),
 * the projects it may reach ({@see UserApiProjectRules}; null or left out:
 * every one) and a lifetime (`90d`; null or left out: it never expires).
 */
final class McpTokenRequest extends FormRequest
{
    use LimitsToProjects, RefusesUnknownFields;

    /**
     * The token is an MCP key, so it takes the same check as
     * `POST /user-api/tokens` with kind `mcp`: while MCP is off for the user
     * (the panel's switch or the plan) no key is made.
     */
    public function authorize(UserApiAccess $access): bool
    {
        $user = $this->panelUser();

        return $user !== null && $access->issueRefusal($user, UserApiKind::MCP) === null;
    }

    /**
     * A user MCP is off for because the panel's switch is off, or their
     * service is suspended or not active, is told so, as `<panel>/mcp` itself
     * and a REST key answer them; any other reason keeps the generic message.
     */
    protected function failedAuthorization(): void
    {
        $user = $this->panelUser();
        $refusal = $user === null ? null : app(UserApiAccess::class)->issueRefusal($user, UserApiKind::MCP);

        throw new AuthorizationException(McpTurnedOff::forUser($refusal));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(McpProjectScope $scope): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'not_regex:'.UserApiTokenStoreRequest::UNSHOWABLE],
            'commands' => ['sometimes', 'nullable', 'array', 'min:1', 'max:2000'],
            'commands.*' => ['string', 'distinct', 'max:255'],
            'expires_in' => ['sometimes', 'nullable', 'string', 'max:16', ExpiresIn::RULE, ExpiresIn::notTooLong()],
            ...UserApiProjectRules::rules($this->panelUser(), $scope),
        ];
    }

    public function tokenName(): string
    {
        return Payload::string($this->validated('name'));
    }

    /**
     * @return list<string>|null
     */
    public function commands(): ?array
    {
        /** @var mixed $commands */
        $commands = $this->validated('commands');

        return is_array($commands) ? Payload::strings($commands) : null;
    }

    public function expiresIn(): ?string
    {
        return Payload::nullableString($this->validated('expires_in'));
    }
}
