<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * A queued notification about a project whose mirror row went before the queue
 * delivered it (a sync dropped the row of a project the Engine no longer lists).
 * The mirror's own directory owns this lookup of a row by id and the unsaved
 * model rebuilt from the queued snapshot, so the notification does not query the
 * mirror itself (ApplicationQueryRule).
 */
final class DeletedApplication
{
    /**
     * The unsaved model of a deleted row, with nothing left to load (the
     * presenter must not query for it), or null while the row still exists.
     *
     * @param  array<array-key, mixed>  $snapshot
     * @param  list<string>  $columns
     */
    public static function fromSnapshot(mixed $id, array $snapshot, array $columns): ?Application
    {
        if (Application::query()->whereKey($id)->exists()) {
            return null;
        }

        $application = new Application;
        $application->forceFill(array_intersect_key($snapshot, array_flip($columns)));
        $application->setRelation('stagingOf', null);
        $application->setRelation('applicationLabels', new EloquentCollection);
        $application->setRelation('wordpressAsyncStatuses', new EloquentCollection);
        $application->setRelation('stagings', new EloquentCollection);

        return $application;
    }
}
