<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use PanelAlpha\Community\Http\Controllers\Concerns\AnswersHubCalls;
use PanelAlpha\Community\Hub\CommunityHubPanel;
use PanelAlpha\Community\Hub\PanelAppId;
use PanelAlpha\EngineClient\Support\Payload;
use PanelAlpha\Hub\HubClient;
use Throwable;

/**
 * "Upgrade Now": the panel sends its install id (`app_id`) to PanelAlpha Hub,
 * the Hub answers an order URL and the browser is sent there
 * (hub-connect-contract.md §11). The plan, the payment and the paid version's
 * install command are all on the Hub, so the panel has no return page.
 */
class UpgradeController extends Controller
{
    use AnswersHubCalls;

    public function __construct(
        private readonly HubClient $hub,
        private readonly PanelAppId $appId,
        private readonly CommunityHubPanel $panel,
    ) {}

    /**
     * A failed call logs the exception class only: a transport message may
     * carry the request URL.
     */
    public function start(): JsonResponse
    {
        try {
            $response = $this->hub->createUpgradeLink($this->appId->get(), $this->panel->adminUrl());
        } catch (Throwable $e) {
            Log::warning('PanelAlpha Hub upgrade link failed', ['exception' => $e::class]);

            return $this->error(self::HUB_UNREACHABLE, 502);
        }

        if (! $response->successful()) {
            return $this->hubRefusal($response);
        }

        $url = Payload::string($response->json('url'));
        if (! HubClient::isHubUrl($url)) {
            return $this->error(self::HUB_UNEXPECTED_ADDRESS, 502);
        }

        return new JsonResponse(['url' => $url]);
    }
}
