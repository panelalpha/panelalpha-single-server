<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Support\Sleep;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * The short reads after an Engine write that answered too slowly: the Engine
 * may still have made the change, so its list is read again a few times, with
 * a pause between, until a read gives an answer. A read the Engine fails is as
 * busy as the write was, so the next one may get through.
 */
final class EngineLookups
{
    /**
     * The first non-null answer of $look, or null when no look gave one.
     *
     * @template T
     *
     * @param  callable(): (T|null)  $look
     * @return T|null
     */
    public static function first(callable $look, int $looks, int $pauseSeconds): mixed
    {
        for ($attempt = 1; $attempt <= $looks; $attempt++) {
            try {
                $answer = $look();
                if ($answer !== null) {
                    return $answer;
                }
            } catch (EngineException) {
                // As busy as the write was: the next look may get through.
            }
            if ($attempt < $looks) {
                Sleep::sleep($pauseSeconds);
            }
        }

        return null;
    }
}
