<?php

namespace PanelAlpha\ClientArea\Http\Requests\Mcp;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Http\Requests\RefusesUnknownFields;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * PUT /mcp-tokens/{id}/commands – the MCP tools a token may call (null:
 * every tool).
 */
final class McpTokenCommandsRequest extends FormRequest
{
    use RefusesUnknownFields;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'commands' => ['present', 'nullable', 'array', 'min:1', 'max:2000'],
            'commands.*' => ['string', 'distinct', 'max:255'],
            // The token's Engine, read by the controller.
            'engine_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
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
}
