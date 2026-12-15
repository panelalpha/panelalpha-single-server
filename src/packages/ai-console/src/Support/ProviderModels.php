<?php

namespace PanelAlpha\AiConsole\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The models a provider offers, as the provider itself lists them (laravel/ai
 * has no model listing): the Settings page's AI Console tab fills its model field from it.
 *
 * Each driver is asked at the base URL laravel/ai would send the turns to
 * (the configured URL, else the driver's default), with the driver's own
 * auth header. The answer is cached per driver, URL and key for a few
 * minutes; a refusal is not cached.
 */
final class ProviderModels
{
    /** Seconds one listing request may take (and its connection). */
    public const int TIMEOUT = 10;

    private const int CONNECT_TIMEOUT = 5;

    /** How long a listing is kept. */
    public const int CACHE_SECONDS = 300;

    /** The longest list answered (a gateway can list thousands). */
    private const int MAX_MODELS = 2000;

    /** Ollama is asked each model's context length (`/api/show`) only for this many models. */
    private const int OLLAMA_SHOW_MAX = 30;

    /** Pages read from a paginated listing (Anthropic, Gemini). */
    private const int MAX_PAGES = 5;

    /** laravel/ai's default base URL of each driver (its `Creates*Client` traits). */
    public const array BASE_URLS = [
        'anthropic' => 'https://api.anthropic.com/v1',
        'openai' => 'https://api.openai.com/v1',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta',
        'mistral' => 'https://api.mistral.ai/v1',
        'ollama' => 'http://localhost:11434',
        'openrouter' => 'https://openrouter.ai/api/v1',
        'deepseek' => 'https://api.deepseek.com/v1',
        'xai' => 'https://api.x.ai/v1',
        'groq' => 'https://api.groq.com/openai/v1',
    ];

    /** The drivers answering an OpenAI-style `GET {url}/models`. */
    private const array OPENAI_STYLE = ['openai', 'openai-compatible', 'mistral', 'groq', 'deepseek', 'xai'];

    /** The fields a model list names a model's context length in, by provider. */
    private const array CONTEXT_FIELDS = [
        'context_length', 'context_window', 'max_context_length', 'max_model_len', 'max_input_tokens', 'inputTokenLimit',
    ];

    /**
     * @return list<array{id: string, name?: string, context_length?: int}> sorted by id
     *
     * @throws ModelListException the provider refused, was not reached, or listed nothing
     */
    public function list(string $driver, ?string $url, ?string $key, bool $fresh = false): array
    {
        $base = $this->baseUrl($driver, $url);
        $cacheKey = 'ai-console:models:'.hash('sha256', $driver."\n".$base."\n".hash('sha256', (string) $key));

        $cached = $fresh ? null : self::cached(Cache::get($cacheKey));
        if ($cached !== null) {
            return $cached;
        }

        $models = self::sorted(match ($driver) {
            'anthropic' => $this->anthropic($base, $key),
            'gemini' => $this->gemini($base, $key),
            'ollama' => $this->ollama($base, $key),
            'openrouter' => $this->openAiStyle($base, $key, required: false),
            default => $this->openAiStyle($base, $key, required: true),
        });
        if ($models === []) {
            throw new ModelListException('The provider answered, but listed no models. Type the model name instead.');
        }

        Cache::put($cacheKey, $models, self::CACHE_SECONDS);

        return $models;
    }

    /**
     * @return list<array{id: string, name?: string, context_length?: int}>|null
     */
    private static function cached(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }
        $models = [];
        foreach (Payload::objects($value) as $row) {
            $model = self::model($row, 'id', ['name']);
            if ($model !== null) {
                $models[] = $model;
            }
        }

        return $models === [] ? null : $models;
    }

    /** Whether the console can list this driver's models. */
    public static function supports(string $driver): bool
    {
        return isset(self::BASE_URLS[$driver]) || in_array($driver, self::OPENAI_STYLE, true);
    }

    private function baseUrl(string $driver, ?string $url): string
    {
        if (! self::supports($driver)) {
            throw new ModelListException($driver === 'azure'
                ? 'Azure OpenAI lists deployments, not models: type the deployment name.'
                : 'This provider cannot list its models: type the model name.');
        }
        $url = Settings::asString($url);
        if ($url === null) {
            $url = self::BASE_URLS[$driver] ?? null;
        }
        if ($url === null) {
            throw new ModelListException('Enter the gateway URL first.');
        }

        return rtrim($url, '/');
    }

    /**
     * OpenAI's `GET /models` shape (`{data: [{id, …}]}`), which OpenAI-compatible
     * gateways, Mistral, Groq, DeepSeek, xAI and OpenRouter answer too.
     *
     * @return list<array{id: string, name?: string, context_length?: int}>
     */
    private function openAiStyle(string $base, ?string $key, bool $required): array
    {
        if ($required) {
            $this->requireKey($key);
        }
        $headers = $key === null ? [] : ['Authorization' => 'Bearer '.$key];
        $body = $this->get($this->client($headers), $base.'/models');

        $models = [];
        foreach (Payload::objects($body['data'] ?? $body['models'] ?? null) as $row) {
            $model = self::model($row, 'id', ['name', 'display_name']);
            if ($model !== null) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * Anthropic's `GET /v1/models` (`{data: [{id, display_name}], has_more, last_id}`).
     *
     * @return list<array{id: string, name?: string, context_length?: int}>
     */
    private function anthropic(string $base, ?string $key): array
    {
        $this->requireKey($key);
        $client = $this->client(['x-api-key' => (string) $key, 'anthropic-version' => '2023-06-01']);

        $models = [];
        $after = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->get($client, $base.'/models', array_filter(['limit' => 1000, 'after_id' => $after]));
            foreach (Payload::objects($body['data'] ?? null) as $row) {
                $model = self::model($row, 'id', ['display_name']);
                if ($model !== null) {
                    $models[] = $model;
                }
            }
            $after = Payload::nullableString($body['last_id'] ?? null);
            if (($body['has_more'] ?? false) !== true || $after === null) {
                break;
            }
        }

        return $models;
    }

    /**
     * Gemini's `models.list` (`{models: [{name: "models/…", displayName, inputTokenLimit,
     * supportedGenerationMethods}], nextPageToken}`): the models that generate content.
     *
     * @return list<array{id: string, name?: string, context_length?: int}>
     */
    private function gemini(string $base, ?string $key): array
    {
        $this->requireKey($key);
        $client = $this->client(['x-goog-api-key' => (string) $key]);

        $models = [];
        $token = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->get($client, $base.'/models', array_filter(['pageSize' => 1000, 'pageToken' => $token]));
            foreach (Payload::objects($body['models'] ?? null) as $row) {
                $methods = Payload::strings($row['supportedGenerationMethods'] ?? null);
                if ($methods !== [] && ! in_array('generateContent', $methods, true)) {
                    continue;
                }
                $row['name'] = Str::after(Payload::string($row['name'] ?? ''), 'models/');
                $model = self::model($row, 'name', ['displayName']);
                if ($model !== null) {
                    $models[] = $model;
                }
            }
            $token = Settings::asString($body['nextPageToken'] ?? null);
            if ($token === null) {
                break;
            }
        }

        return $models;
    }

    /**
     * Ollama's `GET /api/tags` (`{models: [{name, model, …}]}`), with each
     * model's context length from `POST /api/show` when the list is short: the
     * Modelfile's `num_ctx` (what Ollama runs it with), else the model's own
     * `<arch>.context_length`.
     *
     * @return list<array{id: string, name?: string, context_length?: int}>
     */
    private function ollama(string $base, ?string $key): array
    {
        $headers = $key === null ? [] : ['Authorization' => 'Bearer '.$key];
        $body = $this->get($this->client($headers), $base.'/api/tags');

        $models = [];
        foreach (Payload::objects($body['models'] ?? null) as $row) {
            $model = self::model($row, 'name', []);
            if ($model !== null) {
                $models[$model['id']] = $model;
            }
        }
        if ($models === [] || count($models) > self::OLLAMA_SHOW_MAX) {
            return array_values($models);
        }

        try {
            $ids = array_keys($models);
            /** @var array<array-key, Response|Throwable> $answers */
            $answers = Http::pool(fn (Pool $pool): array => array_map(
                fn (string $id) => $pool->as($id)->withHeaders($headers)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)
                    ->post($base.'/api/show', ['model' => $id]),
                $ids,
            ));
            foreach ($answers as $id => $answer) {
                $length = $answer instanceof Response && $answer->successful() ? self::ollamaContext(Payload::object($answer->json())) : null;
                if ($length !== null && isset($models[(string) $id])) {
                    $models[(string) $id]['context_length'] = $length;
                }
            }
        } catch (Throwable) {
            // The context length is a convenience: the list stands without it.
        }

        return array_values($models);
    }

    /**
     * @param  array<string, mixed>  $show
     */
    private static function ollamaContext(array $show): ?int
    {
        if (preg_match('/^\s*num_ctx\s+(\d+)/m', Payload::string($show['parameters'] ?? ''), $match) === 1) {
            return (int) $match[1];
        }
        $info = Payload::object($show['model_info'] ?? null);
        foreach (array_keys($info) as $name) {
            $length = Payload::int($info[$name]);
            if (str_ends_with((string) $name, '.context_length') && $length !== null && $length > 0) {
                return $length;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function client(array $headers): PendingRequest
    {
        return Http::withHeaders($headers)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ModelListException
     */
    private function get(PendingRequest $client, string $url, array $query = []): array
    {
        try {
            $response = $client->get($url, $query);
        } catch (ConnectionException $e) {
            throw new ModelListException(sprintf('Could not reach %s: %s', self::host($url), self::reason($e->getMessage())), 0, $e);
        }

        if (! $response->successful()) {
            $reason = self::providerMessage($response);
            $hint = match (true) {
                in_array($response->status(), [401, 403], true) => ' Check the API key.',
                $response->status() === 404 => ' Check the URL.',
                default => '',
            };

            throw new ModelListException(trim(sprintf('The provider refused to list its models (HTTP %d)%s%s', $response->status(), $reason === null ? '.' : ': '.$reason, $hint)));
        }

        if (! is_array($response->json())) {
            throw new ModelListException(sprintf('%s did not answer a model list. Check the URL.', self::host($url)));
        }

        return Payload::object($response->json());
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $nameFields
     * @return array{id: string, name?: string, context_length?: int}|null
     */
    private static function model(array $row, string $idField, array $nameFields): ?array
    {
        $id = Settings::asString($row[$idField] ?? null);
        if ($id === null || strlen($id) > 200) {
            return null;
        }

        $model = ['id' => $id];
        foreach ($nameFields as $field) {
            $name = Settings::asString($row[$field] ?? null);
            if ($name !== null && $name !== $id) {
                $model['name'] = Str::limit($name, 200, '');
                break;
            }
        }
        $top = Payload::object($row['top_provider'] ?? null);
        foreach (self::CONTEXT_FIELDS as $field) {
            $length = Payload::int($row[$field] ?? $top[$field] ?? null);
            if ($length !== null && $length > 0) {
                $model['context_length'] = $length;
                break;
            }
        }

        return $model;
    }

    /**
     * @param  list<array{id: string, name?: string, context_length?: int}>  $models
     * @return list<array{id: string, name?: string, context_length?: int}>
     */
    private static function sorted(array $models): array
    {
        $unique = [];
        foreach ($models as $model) {
            $unique[$model['id']] ??= $model;
        }
        uksort($unique, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

        return array_slice(array_values($unique), 0, self::MAX_MODELS);
    }

    private function requireKey(?string $key): void
    {
        if ($key === null) {
            throw new ModelListException('Enter the API key first: the provider lists its models only to a key.');
        }
    }

    /** The provider's own reason, from the error bodies the providers answer. */
    private static function providerMessage(Response $response): ?string
    {
        $body = Payload::object($response->json());
        $message = Settings::asString(Payload::object($body['error'] ?? null)['message'] ?? null)
            ?? Settings::asString($body['error'] ?? null)
            ?? Settings::asString($body['message'] ?? null)
            ?? Settings::asString($body['detail'] ?? null);

        return $message === null ? null : Str::limit(Str::squish($message), 300);
    }

    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $url;
    }

    /** cURL's reason without the URL it repeats. */
    private static function reason(string $message): string
    {
        $message = (string) preg_replace('/\s*\(see https?:\/\/\S+\)/', '', $message);
        $message = (string) preg_replace('/\s+for\s+https?:\/\/\S+/', '', $message);

        return Str::limit(Str::squish($message), 200);
    }
}
