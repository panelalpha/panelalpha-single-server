<?php

namespace PanelAlpha\Community\Console;

use Illuminate\Console\Command;
use PanelAlpha\Community\ApiAccess\EngineApiToken;
use PanelAlpha\EngineClient\Api\ApiTokensApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Throwable;

/**
 * The owner's REST keys of `<panel>/api/engine`, which the owner's own REST
 * keys on `<panel>/api` replaced: each one is deleted on its Engine, then
 * forgotten, so none keeps reaching the Engine's REST API directly. A token
 * already gone from the Engine is only forgotten; one its Engine cannot
 * delete now is tried again on the next run (hourly, until none is left).
 */
final class RetireEngineApiTokensCommand extends Command
{
    public const string NAME = 'community:retire-engine-api-tokens';

    protected $signature = self::NAME;

    protected $description = 'Delete the REST keys of the retired /api/engine on their Engine.';

    public function handle(EngineResolver $engines): int
    {
        $known = $engines->engineIds();
        EngineApiToken::query()->orderBy('id')->each(static function (EngineApiToken $row) use ($engines, $known): void {
            if (! in_array($row->engine_id, $known, true)) {
                $row->delete();

                return;
            }

            try {
                (new ApiTokensApi($engines->forEngine($row->engine_id)))->deleteToken($row->engine_token_id);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 404) {
                    report($e);

                    return;
                }
            } catch (Throwable $e) {
                report($e);

                return;
            }
            $row->delete();
        });

        return self::SUCCESS;
    }
}
