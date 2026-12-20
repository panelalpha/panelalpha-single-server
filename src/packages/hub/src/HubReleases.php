<?php

namespace PanelAlpha\Hub;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The newest published release of a PanelAlpha product, from the Hub's public
 * release list (`GET {hub}/api/v1/public/releases/{product}`), the list the
 * Engine reads for its own updates too. An answer is kept for an hour; a Hub
 * that does not answer is asked again after five minutes.
 */
final class HubReleases
{
    private const int TIMEOUT = 5;

    private const int CACHE_SECONDS = 3600;

    private const int RETRY_SECONDS = 300;

    /**
     * @return array{version: string, published_at: string|null, url: string|null, notes: string|null}|null
     */
    public function latest(string $product): ?array
    {
        $key = 'hub:releases:'.hash('sha256', $this->baseUrl().'|'.$product);
        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('release', $cached)) {
            return $cached['release'];
        }

        $release = $this->ask($product);
        Cache::put($key, ['release' => $release], $release === null ? self::RETRY_SECONDS : self::CACHE_SECONDS);

        return $release;
    }

    /**
     * @return array{version: string, published_at: string|null, url: string|null, notes: string|null}|null
     */
    private function ask(string $product): ?array
    {
        try {
            $response = Http::acceptJson()->timeout(self::TIMEOUT)->withoutRedirecting()
                ->get($this->baseUrl().'/api/v1/public/releases/'.rawurlencode($product));
        } catch (Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        $latest = $response->json('data.latest');
        $version = is_array($latest) ? self::text($latest, 'version') : null;
        if ($version === null) {
            return null;
        }

        return [
            'version' => $version,
            'published_at' => self::text($latest, 'publishedAt'),
            'url' => self::text($latest, 'url'),
            'notes' => self::text($latest, 'notes'),
        ];
    }

    private function baseUrl(): string
    {
        return rtrim(config()->string('hub.url'), '/');
    }

    /** @param  array<mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
