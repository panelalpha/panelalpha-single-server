<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Container project action – the CA sends `{action}`. `down` (compose down:
 * stop and remove every container) is not offered, so it is refused here too.
 * `start` is taken as `up` ({@see engineParams()}), as the per-service action
 * names it, so a project stopped with this route can be started again.
 */
final class ContainerActionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:up,start,stop,restart,pull'],
        ];
    }

    /**
     * The body the Engine takes: it starts a whole project with `up` only.
     *
     * @return array<string, mixed>
     */
    public function engineParams(): array
    {
        $params = $this->validated();
        if (($params['action'] ?? null) === 'start') {
            $params['action'] = 'up';
        }

        return $params;
    }
}
