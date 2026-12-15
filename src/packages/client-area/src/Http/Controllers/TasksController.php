<?php

namespace PanelAlpha\ClientArea\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\TaskList;

/**
 * The Tasks view's list (`GET /api/community/tasks`) for the signed-in user,
 * in every edition: the bound {@see TaskList} answers (the Community panel's
 * owner gets the Engine's whole list, a user of a panel with several users
 * the tasks of the projects they see). `project` narrows it to one of the
 * user's projects (404 for any other). `logs` reads one task's log for the
 * expanded row.
 */
final class TasksController extends Controller
{
    public function index(Request $request, ApplicationRepository $applications, TaskList $tasks): JsonResponse
    {
        $data = Validator::make($request->query(), [
            'page' => ['integer', 'min:1'],
            'per_page' => ['in:15,50,100'],
            'status' => ['in:active,queued,running,completed,failed,cancelled'],
            'action' => ['string', 'max:64', 'regex:/^[a-z_]+$/'],
            'project' => ['integer', 'min:1'],
        ])->validate();

        $filters = ['per_page' => (int) ($data['per_page'] ?? 50)];
        if (isset($data['page'])) {
            $filters['page'] = (int) $data['page'];
        }
        foreach (['status', 'action'] as $key) {
            if (isset($data[$key])) {
                $filters[$key] = (string) $data[$key];
            }
        }

        /** @var \Illuminate\Contracts\Auth\Authenticatable $user */
        $user = $request->user();

        // A project the user does not see is a 404 (ModelNotFoundException).
        $project = isset($data['project']) ? $applications->findForUser($user, (int) $data['project']) : null;

        return response()->json($tasks->page($user, $filters, $project));
    }

    /**
     * One page of a listed task's log (`GET /api/community/tasks/{task}/logs`):
     * the Tasks view's expanded row. `{task}` is the row's `id`; `after_id`
     * continues after the previous page's `next_after_id`. A task the list
     * would not show the user is a 404.
     */
    public function logs(Request $request, TaskList $tasks, string $task): JsonResponse
    {
        $data = Validator::make($request->query(), [
            'after_id' => ['integer', 'min:0'],
        ])->validate();

        /** @var \Illuminate\Contracts\Auth\Authenticatable $user */
        $user = $request->user();

        return response()->json(['data' => $tasks->logs($user, $task, (int) ($data['after_id'] ?? 0))]);
    }
}
