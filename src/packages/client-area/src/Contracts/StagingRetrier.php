<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Re-run the copy for a failed staging. The Engine has no restage call, so the
 * panel deletes the failed project and creates it again under the same
 * username and domain.
 */
interface StagingRetrier
{
    /**
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    public function retry(Application $parent, Application $staging, array $params): Application;
}
