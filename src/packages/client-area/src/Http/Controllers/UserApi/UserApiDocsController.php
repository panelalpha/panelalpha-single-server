<?php

namespace PanelAlpha\ClientArea\Http\Controllers\UserApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;

/**
 * `GET /api/user-api/openapi.json`: the OpenAPI document of the `<panel>/api`
 * routes a REST key may call ({@see UserApiDocument}), the ones the caller's
 * account can use; a browser and any REST key read it.
 */
final class UserApiDocsController extends Controller
{
    public function __invoke(Request $request, UserApiDocument $document): JsonResponse
    {
        return JsonResponse::fromJsonString($document->json($request->user()));
    }
}
