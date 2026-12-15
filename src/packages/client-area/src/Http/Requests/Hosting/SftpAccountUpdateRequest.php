<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /server-accounts/{id}/sftp-accounts/{user} – the old SftpAccountRequest
 * update rules, aligned with the Engine's SftpAccountUpdateRequest.
 */
final class SftpAccountUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return SftpAccountStoreRequest::credentialRules();
    }
}
