<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Onboarding\WordPressOrg;

/**
 * Core update – `version` is required; `create_backup` is accepted.
 *
 * The Engine queues any version and the update then fails on the site, so a
 * version must be well formed and
 * one wordpress.org offers, as on install ({@see InstallWordPressRequest}). An
 * unreachable catalogue refuses nothing.
 *
 * An untouched dialog checkbox reaches the server as `null`; it means the box
 * was not ticked, so it is read as `false` rather than refused.
 */
final class CoreUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => [
                'required',
                'string',
                'max:32',
                'regex:/^(latest|\d+\.\d+(\.\d+)?)$/',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === 'latest' || ! is_string($value)) {
                        return;
                    }
                    try {
                        $offered = app(WordPressOrg::class)->availableVersions();
                    } catch (\Throwable $e) {
                        report($e);

                        return;
                    }
                    if ($offered !== [] && ! in_array($value, $offered, true)) {
                        $fail(InstallWordPressRequest::VERSION_NOT_OFFERED);
                    }
                },
            ],
            'create_backup' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('create_backup') && $this->input('create_backup') === null) {
            $this->merge(['create_backup' => false]);
        }
    }
}
