<?php

namespace Tests\AiConsole\Unit;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\RateLimitedException;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use Tests\TestCase;

/**
 * What a failed turn tells the user: a model provider's refusal names its
 * status, its own reason and where to fix it, never the raw client message.
 */
final class ConsoleErrorMessageTest extends TestCase
{
    public function test_a_refused_model_names_the_status_the_reason_and_the_settings(): void
    {
        // Defensive (not an Engine shape): an OpenAI-compatible gateway's error body
        $response = new Response(new PsrResponse(403, ['Content-Type' => 'application/json'], (string) json_encode(['error' => ['message' => 'Invalid model name passed in model=no-such-model']])));

        $message = ConsoleTurns::errorMessage(new RequestException($response));

        $this->assertSame('The model provider refused the request (HTTP 403): Invalid model name passed in model=no-such-model Check the model name and the API key in Model settings.', $message);
    }

    public function test_a_rate_limit_asks_to_wait(): void
    {
        $this->assertStringContainsString('Wait a moment', ConsoleTurns::errorMessage(new RateLimitedException('429')));
    }
}
