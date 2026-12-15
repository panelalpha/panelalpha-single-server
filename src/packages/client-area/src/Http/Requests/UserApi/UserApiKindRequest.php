<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * A user API read narrowed to one kind (`rest` or `mcp`; left out: both, or
 * `rest` where one kind is needed), a page and some of the user's tokens.
 */
final class UserApiKindRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['sometimes', 'nullable', 'string', Rule::in(UserApiKind::ALL)],
            'token_ids' => ['sometimes', 'array', 'max:200'],
            'token_ids.*' => ['integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            // The activity page takes a page size like the panel's other lists.
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function kind(): ?string
    {
        return Payload::nullableString($this->validated('kind'));
    }

    public function kindOrRest(): string
    {
        return $this->kind() ?? UserApiKind::REST;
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

    public function page(): int
    {
        return Payload::int($this->validated('page')) ?? 1;
    }

    /** null: the activity log's own page size */
    public function perPage(): ?int
    {
        return Payload::int($this->validated('per_page'));
    }
}
