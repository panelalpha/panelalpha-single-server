<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\WordPressSsoRestriction;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the changes of the site's WordPress users: a panel user limited to one
 * WordPress user ({@see WordPressSsoRestriction}) changes only that one, and
 * not its role. Otherwise a new administrator, or another user's new
 * password, would sign them in past the limit.
 */
final class RefuseOtherWordPressUsers
{
    public function __construct(
        private readonly WordPressSsoRestriction $restriction,
        private readonly WordPressService $wordpress,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $application = $request->route('application');
        $user = $request->user();
        $only = $application instanceof Application && $user !== null ? $this->restriction->wordPressUserIdFor($user, $application) : null;

        if ($application instanceof Application && $only !== null
            && ($request->route('userId') !== (string) $only || $this->changesRole($request, $application, $only))) {
            return response()->json(['message' => __('client-area::general.wordpress_user_restricted')], 403);
        }

        return $next($request);
    }

    private function changesRole(Request $request, Application $application, int $userId): bool
    {
        $role = Payload::nullableString($request->input('role'));
        if ($role === null) {
            return false;
        }

        return Payload::strings((array) ($this->wordpress->users($application, null, $userId)[0]['role'] ?? [])) !== [$role];
    }
}
