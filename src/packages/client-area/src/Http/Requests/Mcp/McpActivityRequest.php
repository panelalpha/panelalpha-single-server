<?php

namespace PanelAlpha\ClientArea\Http\Requests\Mcp;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * GET /mcp-tokens/activity – the panel's log of MCP tool calls, filtered to
 * some tokens (the ids `/mcp-tokens` lists, on one Engine when `engine_id`
 * names it) and to Connect AI tokens or OAuth connections.
 */
final class McpActivityRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token_ids' => ['sometimes', 'array', 'max:200'],
            'token_ids.*' => ['integer', 'min:1'],
            'engine_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'token_type' => ['sometimes', 'nullable', 'string', Rule::in([ApiActivityLog::TOKEN_MCP, ApiActivityLog::TOKEN_OAUTH, ApiActivityLog::TOKEN_USER])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return list<int>|null null: every token
     */
    public function tokenIds(): ?array
    {
        /** @var mixed $ids */
        $ids = $this->validated('token_ids');

        return is_array($ids) ? Payload::ints($ids) : null;
    }

    /**
     * The Engine the `token_ids` are on (as `/mcp-tokens` names it); null:
     * the user's tokens by those ids on any Engine.
     */
    public function engineId(): ?int
    {
        return Payload::int($this->validated('engine_id'));
    }

    public function tokenType(): ?string
    {
        return Payload::nullableString($this->validated('token_type'));
    }

    public function page(): int
    {
        return Payload::int($this->validated('page')) ?? 1;
    }
}
