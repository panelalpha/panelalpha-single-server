<?php

namespace PanelAlpha\ClientArea\Http\Concerns;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;

/**
 * The WordPress endpoints need a detected WordPress project; the Client Area
 * hides them for any other, so a call for one is refused up front.
 */
trait RequiresWordPressProject
{
    /**
     * @param  list<string>  $except  controller methods that serve every
     *                                project type
     */
    protected function requireWordPressProject(array $except = []): void
    {
        $this->middleware(static function (Request $request, Closure $next) {
            $application = $request->route('application');
            if ($application instanceof Application && $application->type !== Application::TYPE_WORDPRESS) {
                abort(422, EngineText::NOT_WORDPRESS);
            }

            return $next($request);
        })->except($except);
    }
}
