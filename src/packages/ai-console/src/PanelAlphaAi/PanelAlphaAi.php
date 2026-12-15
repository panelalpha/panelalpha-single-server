<?php

namespace PanelAlpha\AiConsole\PanelAlphaAi;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\Contracts\HubSettings;
use PanelAlpha\Hub\HubClient;
use PanelAlpha\Hub\HubPairing;
use Throwable;

/**
 * The free PanelAlpha AI: a model key the PanelAlpha Hub issues to a paired
 * panel (`HubClient::aiKey()`, contract §12). The Hub decides who gets one and
 * its limits; the key is a LiteLLM virtual key in front of OpenRouter, used
 * through laravel/ai's OpenAI-compatible driver.
 *
 * The key is stored encrypted (`ai-console-panelalpha-key`) together with the
 * pairing it was issued to: once the panel is disconnected or paired with
 * another account, it is dropped. It never reaches the browser.
 *
 * Every edition with the Hub integration offers it
 * ({@see \PanelAlpha\AiConsole\Support\ConsoleConfiguration}): Community in
 * the Client Area's settings, the single-server paid editions in the Admin
 * Area's; a multi-server panel has no Hub integration ({@see available()}).
 * A demo panel pairs with no Hub, so it neither asks the Hub nor sends a
 * stored key ({@see DemoMode}).
 */
final class PanelAlphaAi
{
    /** The console's driver name for it (`ai-console-driver`). */
    public const string DRIVER = 'panelalpha';

    /** The stored key and what came with it (encrypted at rest). */
    public const string KEY_SETTING = 'ai-console-panelalpha-key';

    /** The version of the terms the panel's owner accepted. */
    public const string TERMS_SETTING = 'ai-console-panelalpha-terms';

    /** Bumped when the terms change: the owner accepts them again. */
    public const string TERMS_VERSION = '2026-11-25';

    /** Ask the Hub again after this long, for new limits, models and reset dates. */
    public const int REFRESH_SECONDS = 86400;

    /**
     * The key life a turn needs: the long worker runs one for up to 1800 s. A
     * key the Hub names no `refresh_at` for is replaced this long before its
     * `expires_at`.
     */
    public const int TURN_SECONDS = 1800;

    /** Seconds the Hub's usage answer is kept. */
    public const int USAGE_SECONDS = 60;

    private ?IssuedKey $issued = null;

    private bool $read = false;

    public function __construct(
        private readonly Container $container,
        private readonly PanelSettings $settings,
    ) {}

    /**
     * Whether this panel can be paired with the Hub at all: the product
     * installs `panelalpha/hub` (only the products require it, this package
     * does not) and binds where the pairing lives, and the edition has the
     * Hub integration: a multi-server panel neither connects nor reports, so
     * it gets no key either.
     */
    public function available(): bool
    {
        return class_exists(HubClient::class)
            && $this->container->bound(HubSettings::class) && $this->container->bound(HubPanel::class)
            && ! $this->container->make(PlanFeatures::class)->has(PlanFeature::MULTI_SERVER);
    }

    public function paired(): bool
    {
        return $this->pairing()?->isPaired() ?? false;
    }

    public function termsAccepted(): bool
    {
        return $this->setting(self::TERMS_SETTING) === self::TERMS_VERSION;
    }

    public function acceptTerms(): void
    {
        $this->settings->set(self::TERMS_SETTING, self::TERMS_VERSION);
    }

    /**
     * The stored key for this pairing, or null: none fetched yet, or fetched
     * for a pairing that is gone (then it is deleted).
     */
    public function stored(): ?IssuedKey
    {
        if (! $this->read) {
            $this->read = true;
            $this->issued = IssuedKey::fromJson($this->setting(self::KEY_SETTING));
        }
        if ($this->issued === null) {
            return null;
        }
        if ($this->issued->server !== $this->serverHash()) {
            // Issued to a pairing that is gone (disconnected, or paired with another account).
            if ($this->available()) {
                $this->forget();
            }

            return null;
        }

        return $this->issued;
    }

    /** The key a turn sends, or null (none, refused or expired, or a demo panel). */
    public function key(): ?string
    {
        $stored = DemoMode::on() ? null : $this->stored();

        return $stored !== null && $this->usable($stored) ? $stored->key : null;
    }

    private function usable(IssuedKey $stored): bool
    {
        return ! $stored->rotate && ! $stored->expired();
    }

    /**
     * The key ready for a turn: the stored one, else (past its refresh time,
     * once a day, or after it was refused) the Hub's.
     *
     * @throws PanelAlphaAiException
     */
    public function ensure(): IssuedKey
    {
        if (DemoMode::on()) {
            throw PanelAlphaAiException::demo();
        }
        if (! $this->paired()) {
            throw PanelAlphaAiException::notConnected();
        }
        if (! $this->termsAccepted()) {
            throw PanelAlphaAiException::terms();
        }

        $stored = $this->stored();
        if ($stored !== null && $this->usable($stored) && ! $stored->stale(self::REFRESH_SECONDS, self::TURN_SECONDS)) {
            return $stored;
        }

        try {
            return $this->fetch($stored !== null && $stored->rotate);
        } catch (PanelAlphaAiException $e) {
            // A key due for refresh keeps working while the Hub is down, until it expires; a refused one does not.
            if ($stored !== null && $this->usable($stored) && $e->error === PanelAlphaAiException::UNAVAILABLE) {
                return $stored;
            }

            throw $e;
        }
    }

    /**
     * Ask the Hub for the key and store it.
     *
     * @throws PanelAlphaAiException
     */
    public function fetch(bool $rotate = false): IssuedKey
    {
        if (DemoMode::on()) {
            throw PanelAlphaAiException::demo();
        }
        $hub = $this->client();
        $server = $this->serverHash();
        if ($hub === null || $server === null) {
            throw PanelAlphaAiException::notConnected();
        }

        try {
            $response = $hub->aiKey($rotate);
        } catch (Throwable $e) {
            throw self::unreachable('PanelAlpha AI key request failed', $e);
        }
        $this->refuseUnless($response);

        $issued = IssuedKey::fromHub($server, Payload::object($response->json()), now()->toIso8601String());
        if ($issued === null) {
            Log::warning('PanelAlpha AI key answer was not usable', ['status' => $response->status()]);

            throw new PanelAlphaAiException('PanelAlpha gave no usable AI key. Try again later.', 503, PanelAlphaAiException::UNAVAILABLE);
        }
        $this->store($issued);

        return $issued;
    }

    /**
     * The model provider refused the stored key (401): the next turn asks the
     * Hub for a new one.
     */
    public function refused(): void
    {
        $stored = $this->stored();
        if ($stored !== null) {
            $this->store($stored->refused());
        }
    }

    /** Drop the stored key. */
    public function forget(): void
    {
        $this->settings->forget(self::KEY_SETTING);
        $this->issued = null;
        $this->read = true;
    }

    /**
     * What the account spent of its budget, from the Hub (kept a minute).
     *
     * @return array{spent_usd: float, budget_usd: float|null, resets_at: string|null}
     *
     * @throws PanelAlphaAiException
     */
    public function usage(): array
    {
        if (DemoMode::on()) {
            throw PanelAlphaAiException::demo();
        }
        $hub = $this->client();
        $server = $this->serverHash();
        if ($hub === null || $server === null) {
            throw PanelAlphaAiException::notConnected();
        }

        $cacheKey = 'ai-console:panelalpha-usage:'.$server;
        $cached = self::usageFrom(Cache::get($cacheKey));
        if ($cached !== null) {
            return $cached;
        }

        try {
            $response = $hub->aiKeyUsage();
        } catch (Throwable $e) {
            throw self::unreachable('PanelAlpha AI usage request failed', $e);
        }
        $this->refuseUnless($response);

        $usage = self::usageFrom($response->json());
        if ($usage === null) {
            throw new PanelAlphaAiException('PanelAlpha gave no usage. Try again later.', 503, PanelAlphaAiException::UNAVAILABLE);
        }
        Cache::put($cacheKey, $usage, self::USAGE_SECONDS);

        return $usage;
    }

    /**
     * What the Settings page shows: never the key.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $available = $this->available();
        $stored = $available ? $this->stored() : null;

        return [
            'available' => $available,
            'paired' => $available && $this->paired(),
            'terms_accepted' => $this->termsAccepted(),
            'terms_version' => self::TERMS_VERSION,
            'has_key' => $stored !== null && $this->usable($stored),
            'models' => $stored->models ?? [],
            'default_model' => $stored?->defaultModel,
            'plan' => $stored?->plan,
            'limits' => $stored?->limits,
        ];
    }

    /** The model a turn uses: the chosen one when the Hub still offers it, else the Hub's default. */
    public function model(?string $chosen): ?string
    {
        $stored = $this->stored();
        if ($stored === null) {
            return $chosen;
        }

        return $stored->offered($chosen) !== null ? $chosen : $stored->defaultModel;
    }

    public function offers(string $model): bool
    {
        return $this->stored()?->offered($model) !== null;
    }

    /** The context window the Hub names for a model, or null. */
    public function contextWindow(?string $model): ?int
    {
        return $this->stored()?->offered($model)['context_length'] ?? null;
    }

    /** A positive whole limit the Hub set (`limits.rpm`, `max_output_tokens`, `max_steps`), or null. */
    public function limit(string $name): ?int
    {
        $limits = $this->stored()?->limits;
        $value = match ($name) {
            'rpm' => $limits['rpm'] ?? null,
            'max_output_tokens' => $limits['max_output_tokens'] ?? null,
            'max_steps' => $limits['max_steps'] ?? null,
            default => null,
        };

        return $value !== null && $value > 0 ? $value : null;
    }

    /** When the budget is full again, as the Hub said it, or null. */
    public function resetsAt(): ?string
    {
        return $this->stored()?->limits['resets_at'];
    }

    /** Whether the Hub gives this account the free plan (an upgrade raises the limit). */
    public function freePlan(): bool
    {
        return $this->stored()?->plan === 'free';
    }

    private function store(IssuedKey $issued): void
    {
        $this->settings->set(self::KEY_SETTING, $issued->toJson());
        $this->issued = $issued;
        $this->read = true;
    }

    /**
     * @throws PanelAlphaAiException
     */
    private function refuseUnless(Response $response): void
    {
        if ($response->successful()) {
            return;
        }
        $status = $response->status();
        $skew = $status === 401 && $this->paired() ? $this->pairing()?->clockSkew() : null;
        if ($skew !== null) {
            // The Hub refused this server's clock; the pairing and its key stay.
            throw new PanelAlphaAiException(HubClient::clockMessage($skew), 503, PanelAlphaAiException::UNAVAILABLE);
        }
        if ($status === 401) {
            // HubClient forgot the pairing already.
            $this->forget();

            throw PanelAlphaAiException::notConnected();
        }
        if ($status === 403) {
            $message = Payload::nullableString($response->json('message'));

            throw new PanelAlphaAiException($message ?? 'This PanelAlpha account cannot use the free PanelAlpha AI.', 403, PanelAlphaAiException::NOT_ELIGIBLE);
        }
        if ($status === 429) {
            throw new PanelAlphaAiException('PanelAlpha is limiting requests. Try again in a minute.', 429, PanelAlphaAiException::RATE_LIMITED);
        }
        Log::warning('PanelAlpha AI request refused', ['status' => $status]);

        throw new PanelAlphaAiException('PanelAlpha could not answer (HTTP '.$status.'). Try again later.', 503, PanelAlphaAiException::UNAVAILABLE);
    }

    private static function unreachable(string $log, Throwable $e): PanelAlphaAiException
    {
        // The class only: a transport message may carry the request URL.
        Log::warning($log, ['exception' => $e::class]);

        return new PanelAlphaAiException('PanelAlpha could not be reached. Try again in a moment.', 503, PanelAlphaAiException::UNAVAILABLE, $e);
    }

    /**
     * @return array{spent_usd: float, budget_usd: float|null, resets_at: string|null}|null
     */
    private static function usageFrom(mixed $value): ?array
    {
        $usage = Payload::object($value);
        $spent = IssuedKey::usd($usage['spent_usd'] ?? null);

        return $spent === null ? null : [
            'spent_usd' => $spent,
            'budget_usd' => IssuedKey::usd($usage['budget_usd'] ?? null),
            'resets_at' => IssuedKey::date($usage['resets_at'] ?? null),
        ];
    }

    /** The pairing a key belongs to, hashed: the server id itself is not stored twice. */
    private function serverHash(): ?string
    {
        $pairing = $this->pairing();
        $serverId = $pairing !== null && $pairing->isPaired() ? $pairing->serverId() : null;

        return $serverId !== null ? hash('sha256', $serverId) : null;
    }

    private function pairing(): ?HubPairing
    {
        return $this->available() ? $this->container->make(HubPairing::class) : null;
    }

    private function client(): ?HubClient
    {
        return $this->paired() ? $this->container->make(HubClient::class) : null;
    }

    private function setting(string $name): ?string
    {
        try {
            return Payload::nullableString($this->settings->get($name));
        } catch (Throwable) {
            // No settings table yet (a fresh install migrating).
            return null;
        }
    }
}
