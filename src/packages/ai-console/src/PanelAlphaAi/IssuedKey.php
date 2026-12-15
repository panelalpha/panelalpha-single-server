<?php

namespace PanelAlpha\AiConsole\PanelAlphaAi;

use Illuminate\Support\Carbon;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * A PanelAlpha AI key as the Hub issued it (contract §12) and the panel
 * stores it: the key, the https gateway, the models the Hub offers, the
 * account's plan and limits, the pairing it belongs to (`server`, the
 * server id's SHA-256), when it was fetched and whether the gateway refused
 * it (`rotate`: the next fetch asks for a new one).
 *
 * The Hub rotates the key (every 30 minutes): `refresh_at` is when the panel
 * asks for the next one, `expires_at` when LiteLLM stops taking this one. The
 * key outlives its refresh by at least the longest turn, so a turn that starts
 * with it ends with it.
 */
final readonly class IssuedKey
{
    /**
     * @param  list<array{id: string, name?: string, context_length?: int, vision?: bool}>  $models
     * @param  array{budget_usd: float|null, period: string|null, resets_at: string|null, rpm: int|null, max_output_tokens: int|null, max_steps: int|null}  $limits
     */
    public function __construct(
        public string $server,
        public string $key,
        public string $baseUrl,
        public array $models,
        public string $defaultModel,
        public ?string $compactionModel,
        public ?string $plan,
        public array $limits,
        public string $fetchedAt,
        public bool $rotate = false,
        public ?string $expiresAt = null,
        public ?string $refreshAt = null,
    ) {}

    /**
     * The Hub's answer, or null when it is not usable: a key, an https base
     * URL and at least one model.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromHub(string $server, array $body, string $fetchedAt, bool $rotate = false): ?self
    {
        $key = Payload::nullableString($body['key'] ?? null);
        $url = Payload::nullableString($body['base_url'] ?? null);
        if ($key === null || $url === null || ! self::httpsUrl($url)) {
            return null;
        }

        $models = [];
        foreach (Payload::objects($body['models'] ?? null) as $row) {
            $model = self::model($row);
            if ($model !== null) {
                $models[$model['id']] = $model;
            }
        }
        if ($models === []) {
            return null;
        }
        $default = Payload::nullableString($body['default_model'] ?? null);
        $default = $default !== null && isset($models[$default]) ? $default : (string) array_key_first($models);
        $compaction = Payload::nullableString($body['compaction_model'] ?? null);
        $plan = Payload::nullableString($body['plan'] ?? null);

        return new self(
            server: $server,
            key: $key,
            baseUrl: rtrim($url, '/'),
            models: array_values($models),
            defaultModel: $default,
            compactionModel: $compaction !== null && isset($models[$compaction]) ? $compaction : null,
            plan: in_array($plan, ['free', 'paid'], true) ? $plan : null,
            limits: self::limits(Payload::object($body['limits'] ?? null)),
            fetchedAt: $fetchedAt,
            rotate: $rotate,
            expiresAt: self::date($body['expires_at'] ?? null),
            refreshAt: self::date($body['refresh_at'] ?? null),
        );
    }

    /** What `toJson()` stored, or null when it is not readable. */
    public static function fromJson(?string $json): ?self
    {
        $stored = Payload::object($json === null ? null : json_decode($json, true));
        $server = Payload::nullableString($stored['server'] ?? null);
        if ($server === null) {
            return null;
        }

        return self::fromHub($server, $stored, Payload::string($stored['fetched_at'] ?? ''), ($stored['rotate'] ?? false) === true);
    }

    public function toJson(): string
    {
        return json_encode([
            'server' => $this->server,
            'key' => $this->key,
            'base_url' => $this->baseUrl,
            'models' => $this->models,
            'default_model' => $this->defaultModel,
            'compaction_model' => $this->compactionModel,
            'plan' => $this->plan,
            'limits' => $this->limits,
            'fetched_at' => $this->fetchedAt,
            'rotate' => $this->rotate,
            'expires_at' => $this->expiresAt,
            'refresh_at' => $this->refreshAt,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** The same key, marked refused. */
    public function refused(): self
    {
        return new self($this->server, $this->key, $this->baseUrl, $this->models, $this->defaultModel, $this->compactionModel, $this->plan, $this->limits, $this->fetchedAt, true, $this->expiresAt, $this->refreshAt);
    }

    /**
     * @return array{id: string, name?: string, context_length?: int, vision?: bool}|null
     */
    public function offered(?string $model): ?array
    {
        foreach ($this->models as $offered) {
            if ($offered['id'] === $model) {
                return $offered;
            }
        }

        return null;
    }

    /** Whether LiteLLM no longer takes it. */
    public function expired(): bool
    {
        return $this->expiresAt !== null && Carbon::parse($this->expiresAt)->isPast();
    }

    /**
     * Whether the Hub should be asked again: past `refresh_at` (else within
     * `$life` seconds of `expires_at`), past the reset date (new limits), or
     * `$seconds` old.
     */
    public function stale(int $seconds, int $life): bool
    {
        $refresh = $this->refreshAt !== null ? Carbon::parse($this->refreshAt)
            : ($this->expiresAt !== null ? Carbon::parse($this->expiresAt)->subSeconds($life) : null);
        if ($refresh !== null && $refresh->isPast()) {
            return true;
        }
        $resets = $this->limits['resets_at'];
        if ($resets !== null && Carbon::parse($resets)->isPast()) {
            return true;
        }
        try {
            return Carbon::parse($this->fetchedAt)->addSeconds($seconds)->isPast();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, name?: string, context_length?: int, vision?: bool}|null
     */
    private static function model(array $row): ?array
    {
        $id = Payload::nullableString($row['id'] ?? null);
        if ($id === null || strlen($id) > 200) {
            return null;
        }
        $model = ['id' => $id];
        $name = Payload::nullableString($row['name'] ?? null);
        if ($name !== null) {
            $model['name'] = mb_substr($name, 0, 200);
        }
        $context = Payload::int($row['context_length'] ?? null);
        if ($context !== null && $context > 0) {
            $model['context_length'] = $context;
        }
        $vision = Payload::bool($row['vision'] ?? null);
        if ($vision !== null) {
            $model['vision'] = $vision;
        }

        return $model;
    }

    /**
     * Only the limits the console reads or shows, in their types.
     *
     * @param  array<string, mixed>  $limits
     * @return array{budget_usd: float|null, period: string|null, resets_at: string|null, rpm: int|null, max_output_tokens: int|null, max_steps: int|null}
     */
    private static function limits(array $limits): array
    {
        $period = Payload::nullableString($limits['period'] ?? null);

        return [
            'budget_usd' => self::usd($limits['budget_usd'] ?? null),
            'period' => $period !== null ? mb_substr($period, 0, 20) : null,
            'resets_at' => self::date($limits['resets_at'] ?? null),
            'rpm' => Payload::int($limits['rpm'] ?? null),
            'max_output_tokens' => Payload::int($limits['max_output_tokens'] ?? null),
            'max_steps' => Payload::int($limits['max_steps'] ?? null),
        ];
    }

    /** A dollar amount the Hub sent, rounded to a hundredth of a cent, or null. */
    public static function usd(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? round((float) $value, 4) : null;
    }

    /** An ISO 8601 time the Hub sent, in UTC, or null. */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->toIso8601ZuluString();
        } catch (Throwable) {
            return null;
        }
    }

    private static function httpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment']);
    }
}
