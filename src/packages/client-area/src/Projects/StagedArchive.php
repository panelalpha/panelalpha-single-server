<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Api\FilesApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Throwable;

/**
 * A deploy archive uploaded into the project's home for the Engine to deploy
 * from.
 */
final class StagedArchive
{
    /**
     * Delete it once no deploy needs it. Best effort: a failed delete is
     * reported and never hides the outcome of the deploy it belonged to. The
     * Engine removes the archive itself once its deploy has read it, so a 404
     * means it is already gone.
     *
     * @param  string|null  $path  home-relative; null or empty deletes nothing
     */
    public static function delete(Application $application, ?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        try {
            (new FilesApi($application->engine()))->remove($application->engineProject(), $path);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                report($e);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
