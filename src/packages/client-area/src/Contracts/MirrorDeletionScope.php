<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Database\Eloquent\Builder;
use PanelAlpha\ClientArea\Models\Application;

/**
 * One constraint on the sync's "delete the rows the Engine no longer lists"
 * query: it keeps a row the Engine dropped for a while (e.g. during the classic
 * onboarding replace) so the CA's id survives. Tagged under {@see self::TAG}.
 */
interface MirrorDeletionScope
{
    /**
     * The container tag the sync resolves every scope from.
     */
    public const string TAG = 'mirror-deletion-scopes';

    /**
     * @param  Builder<Application>  $query
     */
    public function apply(Builder $query): void;
}
