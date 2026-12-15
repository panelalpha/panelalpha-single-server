<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Hosting\SiteProtectionService;
use PanelAlpha\ClientArea\Http\Requests\Hosting\IpAccessRuleRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SitePasswordRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * `/projects/{application}/site-protection`: a project's site password and
 * IP rules (every edition). The read needs only the project; the writes need
 * `wordpress.manage_security`, the privilege of the project's Security page.
 * Every answer is the whole state, so a page redraws from any of them. No
 * route of the old panel: it had neither.
 */
final class SiteProtectionController extends Controller
{
    public function __construct(private readonly SiteProtectionService $protection) {}

    public function show(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->protection->state($application)]);
    }

    public function setPassword(SitePasswordRequest $request, Application $application): JsonResponse
    {
        $validated = $request->validated();
        $username = Payload::nullableString($validated['username'] ?? null);
        $this->protection->setPassword($application, Payload::string($validated['password'] ?? null), $username);
        // Never the password.
        request()->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['username' => $username]]);

        return response()->json(['data' => $this->protection->state($application)]);
    }

    public function removePassword(Application $application): JsonResponse
    {
        $this->protection->removePassword($application);

        return response()->json(['data' => $this->protection->state($application)]);
    }

    public function storeRule(IpAccessRuleRequest $request, Application $application): JsonResponse
    {
        $validated = $request->validated();
        $rule = $this->protection->addRule(
            $application,
            Payload::string($validated['action'] ?? null),
            Payload::string($validated['address'] ?? null),
            Payload::nullableString($validated['note'] ?? null),
        );
        request()->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['action' => $rule['action'], 'address' => $rule['address']]]);

        return response()->json(['data' => $this->protection->state($application)], 201);
    }

    public function destroyRule(Request $request, Application $application, string $rule): JsonResponse
    {
        $this->protection->deleteRule($application, $rule);
        $request->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['rule' => $rule]]);

        return response()->json(['data' => $this->protection->state($application)]);
    }
}
