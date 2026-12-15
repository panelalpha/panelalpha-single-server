<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * A user token's new `permissions`, each a name the user's catalogue offers
 * for the token's kind; null for every one. A token of another user is a 404
 * in the service.
 */
final class UserApiTokenPermissionsRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(UserApiCatalogue $catalogue): array
    {
        $user = $this->user();

        return UserApiPermissionRules::rules('present', $user instanceof PanelUser ? $catalogue->names($this->tokenKind($user)) : []);
    }

    /**
     * @return list<string>|null
     */
    public function permissions(): ?array
    {
        return UserApiPermissionRules::value($this->validated('permissions'));
    }

    private function tokenKind(PanelUser $user): string
    {
        $kind = UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->whereKey(Payload::int($this->route('id')) ?? 0)
            ->first()?->kind;

        return $kind === UserApiKind::MCP ? UserApiKind::MCP : UserApiKind::REST;
    }
}
