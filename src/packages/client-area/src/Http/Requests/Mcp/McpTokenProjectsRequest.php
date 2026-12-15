<?php

namespace PanelAlpha\ClientArea\Http\Requests\Mcp;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;
use PanelAlpha\ClientArea\Http\Requests\UserApi\LimitsToProjects;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiProjectRules;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;

/**
 * PUT /mcp-tokens/{id}/projects – the projects a Connect AI token reaches,
 * checked as at creation ({@see UserApiProjectRules}): by id or Engine
 * username, null for every one. The field must be sent, so a body that forgot
 * it never lifts a limit.
 */
final class McpTokenProjectsRequest extends FormRequest
{
    use LimitsToProjects, RefusesUnknownFields;

    /**
     * @return array<string, mixed>
     */
    public function rules(McpProjectScope $scope): array
    {
        return [
            ...UserApiProjectRules::rules($this->panelUser(), $scope, 'present'),
            // The token's Engine, read by the controller.
            'engine_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
