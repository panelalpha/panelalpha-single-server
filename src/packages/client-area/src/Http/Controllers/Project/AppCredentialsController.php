<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\AppCredentials;

/**
 * `GET /projects/{id}/app-credentials`: the login the app's recipe had the
 * Engine generate, for the Client Area's "Access details" popup (shown when
 * the user opens the project), and for a REST key and the MCP tool
 * `app_credentials_get`, which run this route.
 *
 * Answer: `{data: {available, login_url, created_at, fields: [{kind, name,
 * value}], note}}` ({@see AppCredentials::reveal()}); `{data: {available:
 * false, …}}` for an app without one. The values are read from the Engine on
 * every call and kept nowhere.
 *
 * The project's owner may always read it. A user the project is shared with
 * needs `hosting.manage_env_file`: the Engine hands the same values in the
 * environment file (`~/.panelalpha/app-credentials.env`). A demo panel refuses
 * it. Each answer that carries a value is recorded on the Logs tab
 * ({@see AppCredentials::ACTION}) with the field kinds, never a value.
 *
 * `POST /projects/{id}/app-credentials/dismiss`: the popup's "Do not show
 * again" ({@see AppCredentials::dismiss()}), under the read's own rule; a
 * panel-database write only, so a demo panel takes it.
 */
final class AppCredentialsController extends Controller
{
    public function show(Request $request, Application $application, AccessResolver $access, ProjectSharing $sharing, RequestActivity $activity): JsonResponse
    {
        $this->authorizeRead($request, $application, $access, $sharing);

        $credentials = AppCredentials::reveal($application);

        if ($credentials['fields'] !== []) {
            $this->record($request, $application, $credentials['fields'], $activity);
        }

        return response()->json(['data' => $credentials]);
    }

    public function dismiss(Request $request, Application $application, AccessResolver $access, ProjectSharing $sharing): JsonResponse
    {
        $user = $this->authorizeRead($request, $application, $access, $sharing);

        AppCredentials::dismiss($application, $user);

        return response()->json(['data' => ['dismissed' => true]]);
    }

    /**
     * The owner always, a share with {@see AppCredentials::PRIVILEGE}.
     */
    private function authorizeRead(Request $request, Application $application, AccessResolver $access, ProjectSharing $sharing): Authenticatable
    {
        $user = $request->user() ?? abort(401);

        if (! $sharing->describe($application, $user)['owned']
            && ! $access->allows($user, $application, AppCredentials::PRIVILEGE)
        ) {
            abort(403, 'You do not have permission to perform this action.');
        }

        return $user;
    }

    /**
     * The Logs tab's entry of a reveal. `LogActivity` records only changes,
     * so this read records itself; a failed write never fails the answer.
     *
     * @param  list<array{kind: string, name: string, value: string}>  $fields
     */
    private function record(Request $request, Application $application, array $fields, RequestActivity $activity): void
    {
        $activity->record($request, AppCredentials::ACTION, $request->user()?->getAuthIdentifier(), $application->id, [
            // The project as `LogActivity` snapshots a deleted one, then the kinds.
            RequestActivity::projectKey($application->id) => [
                'id' => $application->id,
                'name' => $application->name,
                'url' => $application->url(),
                'domain' => $application->presentedDomain(),
            ],
            'fields' => array_map(static fn (array $field): string => $field['kind'], $fields),
            'user_agent' => RequestActivity::userAgent($request),
        ]);
    }
}
