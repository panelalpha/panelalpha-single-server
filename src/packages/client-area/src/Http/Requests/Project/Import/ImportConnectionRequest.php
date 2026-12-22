<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\Import;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\IdnUrl;

/**
 * POST /projects/import/test-wordpress-connection and POST
 * /projects/import/import – the old `ImportRequest` rules for
 * the plugin method the CA sends (`OnboardingImportSimpleMethodModal.vue:333-342`,
 * `OnboardingModalWrapper.vue:1779-1785`). The import logs into the old
 * site's wp-admin, so the login and password are always required, as the old
 * `validatePluginImportParams` required them with
 * `using_admin_login_credentials` (still accepted; the manual plugin method
 * it chose against is gone). The FTP fields are accepted as the old request
 * accepted them; the service refuses the FTP method.
 *
 * Which source addresses are allowed is the Engine's rule, not this
 * request's: the panel never connects to the source, and an Engine with
 * private egress allowed takes a LAN address. The import's start asks the
 * Engine before it answers
 * ({@see \PanelAlpha\ClientArea\Projects\WordPressImportService::start()}).
 */
class ImportConnectionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('url')) {
            $this->merge(['url' => IdnUrl::toAscii($this->input('url'))]);
        }
        if ($this->has('login_url')) {
            $this->merge(['login_url' => IdnUrl::toAscii($this->input('login_url'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $plugin = $this->input('type') === 'plugin';

        return [
            'type' => ['bail', 'required', 'string', 'in:plugin,ftp'],
            'url' => ['bail', 'required', 'string', 'url'],
            'service_id' => ['bail', 'required', 'integer'],
            'domain_id' => ['sometimes', 'integer'],
            'login_url' => ['nullable', 'string'],
            'username' => [$plugin ? 'required' : 'nullable', 'string'],
            'password' => [$plugin ? 'required' : 'nullable', 'string'],
            'using_admin_login_credentials' => ['nullable', 'boolean'],
            'ip_address' => ['bail', 'nullable', 'string', 'ip'],
            'protocol' => ['nullable', 'string', 'in:ftp,ftps,sftp'],
            'path' => ['nullable', 'string'],
            'shared_access' => ['array'],
            'shared_access.*' => ['string', 'email'],
        ];
    }
}
