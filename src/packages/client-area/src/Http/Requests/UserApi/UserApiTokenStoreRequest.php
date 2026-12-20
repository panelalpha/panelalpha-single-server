<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ApiKeys\ExpiresIn;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * A new user API token: its kind (`rest` or `mcp`, which must be on for the
 * user, else 403), a name, the operations or tools it may call (null or left
 * out: every one the user's catalogue offers), the projects it may reach
 * ({@see UserApiProjectRules}; null or left out: every one) and a lifetime
 * (`90d`; null or left out: it never expires).
 */
final class UserApiTokenStoreRequest extends FormRequest
{
    use LimitsToProjects, RefusesUnknownFields;

    /**
     * Control and format characters (text direction, zero-width, soft hyphen, byte order mark, tag characters
     * outside a subdivision flag, a zero-width joiner outside an emoji sequence) and the fillers that draw nothing
     * (combining grapheme joiner, Hangul fillers) in a key's name: the name is the only handle the key list, the
     * revoke picker and the activity log show, and such a name shows blank or like another key's.
     */
    public const string UNSHOWABLE = '/[\p{Cc}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}]'
        .'|(?![\x{200D}\x{E0020}-\x{E007F}])\p{Cf}'
        .'|(?<![\p{So}\p{Sk}\x{FE0F}])\x{200D}|\x{200D}(?!\p{So})'
        .'|(?<![\x{1F3F4}\x{E0020}-\x{E007E}])[\x{E0020}-\x{E007F}]/u';

    public function authorize(UserApiAccess $access): bool
    {
        $user = $this->user();
        // A missing or misspelt kind (`MCP`, `bogus`) is the rules' 422 on `kind`, not read as `rest`.
        if ($user instanceof PanelUser && ! in_array($this->input('kind'), UserApiKind::ALL, true)) {
            return true;
        }

        return $user instanceof PanelUser && $access->issueRefusal($user, $this->kind()) === null;
    }

    /**
     * A refusal names the reason (the panel's switch in Settings, the admin's
     * switch in the Admin Area, or the plan) instead of Laravel's bare "This
     * action is unauthorized." The token's own routes are the browser's, so
     * the user reads it in the Client Area.
     */
    protected function failedAuthorization(): void
    {
        $user = $this->user();
        $reason = $user instanceof PanelUser ? app(UserApiAccess::class)->issueRefusal($user, $this->kind()) : null;

        throw new AuthorizationException($reason
            ?? ($this->kind() === UserApiKind::MCP ? 'MCP is not available to your account.' : 'The REST API is not available to your account.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(UserApiCatalogue $catalogue, McpProjectScope $scope): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(UserApiKind::ALL)],
            'name' => ['required', 'string', 'max:255', 'not_regex:'.self::UNSHOWABLE],
            'expires_in' => ['sometimes', 'nullable', 'string', 'max:16', ExpiresIn::RULE, ExpiresIn::notTooLong()],
            ...UserApiPermissionRules::rules('sometimes', $catalogue->names($this->kind())),
            ...UserApiProjectRules::rules($this->panelUser(), $scope),
        ];
    }

    public function kind(): string
    {
        return $this->input('kind') === UserApiKind::MCP ? UserApiKind::MCP : UserApiKind::REST;
    }

    public function tokenName(): string
    {
        return Payload::string($this->validated('name'));
    }

    public function expiresIn(): ?string
    {
        return Payload::nullableString($this->validated('expires_in'));
    }

    /**
     * @return list<string>|null
     */
    public function permissions(): ?array
    {
        return UserApiPermissionRules::value($this->validated('permissions'));
    }
}
