<?php

namespace PanelAlpha\ClientArea\Settings;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Support\SelfProject;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;

/**
 * Switches the panel's own image to a higher single-server edition. The
 * Engine that runs the panel as its project does the work on the host
 * (snapshot, the installer with the image's current tag, health check,
 * rollback); the panel only asks for it and reads how it went.
 *
 * The caller names the edition the image runs now; it comes from the image
 * or the licence server, never from a tier. No licence is checked: a paid
 * image without a paid licence opens on its activation screen.
 */
final class PanelEditionSwitch
{
    /** The single-server editions an image can switch to, in upgrade order. */
    private const array LADDER = [PanelEdition::COMMUNITY, PanelEdition::PRO, PanelEdition::BUSINESS];

    /** The editions a switch may target. */
    public const array TARGETS = [PanelEdition::PRO, PanelEdition::BUSINESS];

    public const string NOT_ON_ENGINE = 'This panel does not run as a project on a PanelAlpha Engine, so it cannot switch its own image. Switch it on the server instead: set the image in the panel\'s compose file to ghcr.io/panelalpha/<edition> with the tag it runs now, then run `docker compose pull && docker compose up -d`. The data on /app/data is kept and migrated.';

    public const string ENGINE_TOO_OLD = 'This Engine cannot switch the panel\'s edition. Update the Engine, then try again, or switch the image on the server.';

    public const string ENGINE_REFUSED = 'The Engine does not let this panel switch its own image: the panel\'s Engine token is not its own project\'s token.';

    public const string ENGINE_UNREACHABLE = 'The Engine could not be reached. Try again in a minute.';

    public const string ENGINE_FAILED = 'The Engine could not start the switch. Try again later.';

    public const string ALREADY_ON_EDITION = 'The panel already runs this edition.';

    public function __construct(private readonly EngineResolver $engines) {}

    /**
     * The editions a panel running `$current` may switch to. A paid
     * single-server image whose licence names no edition may be either one,
     * so only the top edition is safe; a multi-server panel has none.
     *
     * @return list<string>
     */
    public static function targets(string $current): array
    {
        if ($current === PanelEdition::SINGLE_SERVER) {
            return [PanelEdition::BUSINESS];
        }

        $rank = array_search($current, self::LADDER, true);
        if ($rank === false) {
            return [];
        }

        return array_values(array_slice(self::LADDER, $rank + 1));
    }

    /** What makes the switch unavailable here rather than failed. */
    private const array UNAVAILABLE = [PanelEditionRefusal::NOT_ON_ENGINE, PanelEditionRefusal::ENGINE_TOO_OLD, PanelEditionRefusal::ENGINE_REFUSED];

    /**
     * `{edition, targets, available, reason, message, run}`: `run` is the
     * Engine's record of the last switch, null when the switch is not
     * available here (`reason` `not_on_engine`, `engine_too_old` or
     * `engine_refused`).
     *
     * @return array<string, mixed>
     *
     * @throws PanelEditionRefusal
     */
    public function status(string $current): array
    {
        $answer = [
            'edition' => $current,
            'targets' => self::targets($current),
            'available' => false,
            'reason' => null,
            'message' => null,
            'run' => null,
        ];

        try {
            $run = $this->engineCall(fn (SystemApi $system): array => $system->panelEditionStatus());
        } catch (PanelEditionRefusal $refusal) {
            if (! in_array($refusal->reason, self::UNAVAILABLE, true)) {
                throw $refusal;
            }

            return array_replace($answer, ['reason' => $refusal->reason, 'message' => $refusal->getMessage()]);
        }

        return array_replace($answer, ['available' => true, 'run' => $run]);
    }

    /**
     * Asks the Engine to switch the image to `$target`; answers the Engine's
     * queued run as it sent it.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException 422 on `edition`: not a single-server paid edition, or below the current one
     * @throws PanelEditionRefusal
     */
    public function start(string $current, mixed $target): array
    {
        if (! is_string($target) || ! in_array($target, self::TARGETS, true)) {
            throw ValidationException::withMessages(['edition' => ['The edition must be one of: '.implode(', ', self::TARGETS).'.']]);
        }
        if ($target === $current) {
            throw new PanelEditionRefusal(409, PanelEditionRefusal::ALREADY_ON_EDITION, self::ALREADY_ON_EDITION);
        }
        $targets = self::targets($current);
        if (! in_array($target, $targets, true)) {
            throw ValidationException::withMessages(['edition' => [$targets === []
                ? 'This panel cannot switch to another edition.'
                : 'This panel can switch to: '.implode(', ', $targets).'.']]);
        }

        return $this->engineCall(static fn (SystemApi $system): array => $system->switchPanelEdition($target));
    }

    /**
     * @param  callable(SystemApi): array<string, mixed>  $call
     * @return array<string, mixed>
     *
     * @throws PanelEditionRefusal
     */
    private function engineCall(callable $call): array
    {
        $engineId = SelfProject::engineId();
        if ($engineId === null || SelfProject::username() === null) {
            throw new PanelEditionRefusal(409, PanelEditionRefusal::NOT_ON_ENGINE, self::NOT_ON_ENGINE);
        }

        try {
            return $call(new SystemApi($this->engines->forEngine($engineId)));
        } catch (EngineValidationException $e) {
            throw new PanelEditionRefusal(422, self::engineCode($e->response?->json('code'), 'engine_refused'), $e->getMessage(), $e->errors);
        } catch (EngineRequestException $e) {
            throw match (true) {
                in_array($e->engineStatus, [404, 405], true) && $e->engineCode === null => new PanelEditionRefusal(409, PanelEditionRefusal::ENGINE_TOO_OLD, self::ENGINE_TOO_OLD),
                $e->engineStatus === 409 => new PanelEditionRefusal(409, self::engineCode($e->engineCode, 'engine_busy'), $e->getMessage()),
                in_array($e->engineStatus, [401, 403], true) => new PanelEditionRefusal(409, PanelEditionRefusal::ENGINE_REFUSED, self::ENGINE_REFUSED),
                default => new PanelEditionRefusal(502, PanelEditionRefusal::ENGINE_FAILED, self::ENGINE_FAILED),
            };
        } catch (ProjectProtectedException) {
            throw new PanelEditionRefusal(409, PanelEditionRefusal::ENGINE_REFUSED, self::ENGINE_REFUSED);
        } catch (EngineUnavailableException) {
            throw new PanelEditionRefusal(502, PanelEditionRefusal::ENGINE_UNREACHABLE, self::ENGINE_UNREACHABLE);
        } catch (EngineNotConfiguredException) {
            throw new PanelEditionRefusal(409, PanelEditionRefusal::NOT_ON_ENGINE, self::NOT_ON_ENGINE);
        } catch (EngineException) {
            throw new PanelEditionRefusal(502, PanelEditionRefusal::ENGINE_FAILED, self::ENGINE_FAILED);
        }
    }

    private static function engineCode(mixed $code, string $fallback): string
    {
        return is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1 ? $code : $fallback;
    }
}
