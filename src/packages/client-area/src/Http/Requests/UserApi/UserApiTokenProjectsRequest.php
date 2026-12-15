<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use PanelAlpha\ClientArea\Http\Requests\KnownFields;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;

/**
 * A user token's new `projects` ({@see UserApiProjectRules}, as at creation):
 * the projects it is limited to, by id or Engine username, or null for every
 * one. The field must be sent, so a body that forgot it never lifts a limit.
 * A token of another user is a 404 in the service.
 */
final class UserApiTokenProjectsRequest extends FormRequest
{
    use LimitsToProjects;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(McpProjectScope $scope): array
    {
        return UserApiProjectRules::rules($this->panelUser(), $scope, 'present');
    }

    /**
     * Runs before the rules do: a `projects` list over its `max:` is one
     * refusal, before `projects.*` (`distinct`) compares every item with
     * every other one ({@see KnownFields::capLists()}).
     */
    public function withValidator(Validator $validator): void
    {
        KnownFields::capLists($validator->getData(), $validator->getRules());
    }
}
