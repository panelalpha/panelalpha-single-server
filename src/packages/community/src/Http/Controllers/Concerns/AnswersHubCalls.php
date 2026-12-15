<?php

namespace PanelAlpha\Community\Http\Controllers\Concerns;

use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The answers a controller gives the browser when a call to PanelAlpha Hub
 * fails, the same for every Hub call the panel starts.
 */
trait AnswersHubCalls
{
    private const string HUB_UNREACHABLE = 'PanelAlpha could not be reached. Try again.';

    private const string HUB_UNEXPECTED_ADDRESS = 'PanelAlpha sent an unexpected address. Try again.';

    /**
     * The Hub's refusal: its rate limit, else the reason given (its own
     * message unless `$reason` names one), else a plain refusal.
     */
    private function hubRefusal(Response $response, ?string $reason = null): JsonResponse
    {
        if ($response->status() === 429) {
            return $this->error('Too many attempts. Try again in a minute.', 429);
        }
        $message = Payload::string($response->json('message'));

        return $this->error($reason ?? ($message !== '' ? $message : 'PanelAlpha refused the request.'), 422);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
