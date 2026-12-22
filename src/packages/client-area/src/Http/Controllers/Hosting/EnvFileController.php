<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\EnvFileConfirmation;
use PanelAlpha\ClientArea\Hosting\EnvFileService;
use PanelAlpha\ClientArea\Http\Requests\Hosting\EnvFileRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\EnvFileRevealRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\EnvFileUpdateRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The project `.env` editor. The CA addresses it as
 * `/server-accounts/{id}/instances/{instanceId}/env-file`; in single-server the
 * account and the project are the same row, so both ids resolve to one
 * Application. `?path=` selects the file.
 *
 * A browser gets the values masked; one value is read through `reveal`, and
 * reveal and save need a recent confirmation ({@see EnvFileConfirmation}). A
 * REST key reads and writes the file as it is; an MCP call reads it masked,
 * and its save is refused by the tool before it gets here.
 */
final class EnvFileController extends Controller
{
    public function __construct(private readonly EnvFileService $env) {}

    public function meta(Application $application, string $resourceSegment, string $instanceId): JsonResponse
    {
        $this->assertSameInstance($application, $instanceId);

        return response()->json($this->env->meta($application));
    }

    public function show(EnvFileRequest $request, Application $application, string $resourceSegment, string $instanceId): JsonResponse
    {
        $this->assertSameInstance($application, $instanceId);

        $path = Payload::string($request->validated()['path'] ?? '');

        return response()->json(EnvFileConfirmation::interactive($request) || EnvFileConfirmation::mcp($request)
            ? $this->env->showMasked($application, $path)
            : [...$this->env->show($application, $path), 'masked' => false]);
    }

    /**
     * POST …/env-file/confirm: the password, or the authenticator code with
     * two-factor authentication on, for the next reveals and saves.
     */
    public function confirm(Request $request, EnvFileConfirmation $confirmation, Application $application, string $resourceSegment, string $instanceId): JsonResponse
    {
        $this->assertSameInstance($application, $instanceId);
        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 401);
        $confirmation->confirm($request, $user);

        return response()->json(['confirmed' => true, 'seconds' => EnvFileConfirmation::WINDOW]);
    }

    /**
     * POST …/env-file/reveal: the value of one variable, behind the route's
     * confirmation. The activity log records who read which name; the value
     * never goes there.
     */
    public function reveal(EnvFileRevealRequest $request, Application $application, string $resourceSegment, string $instanceId): JsonResponse
    {
        $this->assertSameInstance($application, $instanceId);
        $params = $request->validated();
        $path = Payload::string($params['path'] ?? '');
        $key = Payload::string($params['key'] ?? '');
        $value = $this->env->reveal($application, $path, $key, Payload::int($params['occurrence'] ?? 0) ?? 0);
        if ($value === null) {
            throw ValidationException::withMessages(['key' => [Payload::string(__('client-area::env_file.not_found', ['key' => $key]))]]);
        }

        request()->attributes->set('activity_action', $resourceSegment === 'projects'
            ? 'user.hosting.env_file.reveal.project'
            : 'user.hosting.env_file.reveal');
        request()->attributes->set('activity', ['path' => $path, 'key' => $key]);

        return response()->json(['key' => $key, 'value' => $value]);
    }

    public function update(EnvFileUpdateRequest $request, Application $application, string $resourceSegment, string $instanceId): JsonResponse
    {
        $this->assertSameInstance($application, $instanceId);
        $params = $request->validated();

        // The CA calls the `/projects` form of the old panel's route, so the entry
        // uses its `…update.project` name; set on the canonical request, which the
        // middleware reads instead of the FormRequest copy.
        request()->attributes->set(
            'activity_action',
            $resourceSegment === 'projects'
                ? 'user.hosting.env_file.update.project'
                : 'user.hosting.env_file.update',
        );

        $path = Payload::string($params['path'] ?? '');
        $saved = $this->env->save(
            $application,
            $path,
            Payload::string($params['contents'] ?? ''),
            (bool) $params['restart'],
            EnvFileConfirmation::interactive($request),
        );
        // The names of what changed, never a value.
        if ($saved['changes'] !== null) {
            request()->attributes->set('activity', ['path' => $path, ...$saved['changes']]);
        }

        return response()->json($saved['result'], isset($saved['result']['task_id']) ? 202 : 200);
    }

    /**
     * `{instanceId}` must be the same row as the bound server account; a
     * mismatch is a foreign id, not a silent other project.
     */
    private function assertSameInstance(Application $application, string $instanceId): void
    {
        abort_unless((string) $instanceId === (string) $application->id, 404);
    }
}
