<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /projects/{application}/site-protection/ip-rules – one rule: `allow`
 * or `deny` an IPv4/IPv6 address or a CIDR range, with an optional note.
 */
final class IpAccessRuleRequest extends FormRequest
{
    public const string INVALID_ADDRESS = 'Enter an IP address or a range in CIDR notation, for example 203.0.113.7 or 203.0.113.0/24.';

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('address'))) {
            $this->merge(['address' => trim($this->input('address'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['allow', 'deny'])],
            'address' => ['required', 'string', 'max:64', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! self::isAddress($value)) {
                    $fail(self::INVALID_ADDRESS);
                }
            }],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public static function isAddress(string $value): bool
    {
        $parts = explode('/', $value);
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }

        $max = str_contains($parts[0], ':') ? 128 : 32;

        return preg_match('/^\d{1,3}$/', $parts[1]) === 1 && (int) $parts[1] <= $max;
    }
}
