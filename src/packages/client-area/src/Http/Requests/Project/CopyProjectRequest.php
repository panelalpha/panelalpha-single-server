<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;

/**
 * POST /projects/{application}/copy – the old CopyInstanceRequest.
 */
final class CopyProjectRequest extends FormRequest
{
    public const string NAME_REFUSAL = 'A copy cannot be given a name: it is named after the project it copies.';

    public const string DOMAIN_REFUSAL = 'A copy cannot be given a domain: it keeps the project\'s domain or gets a copied-NNNN one. Change the domain once the copy is ready.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // One of the user's services (Community has exactly one
            // virtual service). The old panel required it; without it the
            // edition takes the user's only service that can take the copy
            // and asks for one when several can (ProjectService::copy()).
            'service_id' => ['nullable', 'integer', Rule::in($this->serviceIds())],
            'user_configurable_options' => ['nullable', 'array'],
            'user_configurable_options.geo_affinity' => ['sometimes', 'string'],
            'user_configurable_options.hosting_plan' => ['sometimes', 'string'],
            // The copy picks its own name and domain, so a `name` or `domain`
            // is refused rather than silently ignored.
            'name' => ['prohibited'],
            'domain' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.prohibited' => self::NAME_REFUSAL,
            'domain.prohibited' => self::DOMAIN_REFUSAL,
        ];
    }

    /**
     * @return list<int>
     */
    private function serviceIds(): array
    {
        $user = $this->user();
        if ($user === null) {
            return [];
        }

        return array_map(static fn ($service): int => $service->id, app(ServiceDirectory::class)->forUser($user));
    }
}
