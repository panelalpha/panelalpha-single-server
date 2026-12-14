<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Static SPA files are served with gzip and with a long `immutable` cache, but
 * only for file names that carry a content hash. index.html and
 * index-seo.html have no hash and must be revalidated on every visit, or users
 * keep old code after a panel update. The Admin Area texts come from
 * /api/admin/{lang}/translation.json, which has its own gzip and no cache rule
 * in nginx. The rest of /api, /mcp and /ws are not touched.
 *
 * The PHP test image has no nginx, so this class pins the wiring and checks
 * the hashed-file regex against real file names (nginx uses PCRE, like
 * preg_match).
 *
 * @see src/config/nginx.conf
 */
final class StaticAssetCacheTest extends TestCase
{
    /** The config as the public copy has it: Copybara drops the private blocks. */
    private function nginx(): string
    {
        return (string) preg_replace(
            '/^[ \t]*(?:#|\/\/) >>> private[^\n]*\n(?:.*\n)*?[ \t]*(?:#|\/\/) <<< private[^\n]*\n/m',
            '',
            (string) file_get_contents(base_path('../config/nginx.conf')),
        );
    }

    /** The `location / { ... }` block of the front server, up to `location /api`. */
    private function spaLocation(): string
    {
        $nginx = $this->nginx();
        $start = strpos($nginx, 'location / {');
        $end = strpos($nginx, 'location ~ ^/api/admin/');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($nginx, (int) $start, (int) $end - (int) $start);
    }

    /** The `location ~ ^/api/admin/[^/]+/translation\.json$ { ... }` block, up to `location /api`. */
    private function translationLocation(): string
    {
        $nginx = $this->nginx();
        $start = strpos($nginx, 'location ~ ^/api/admin/');
        $end = strpos($nginx, 'location /api {');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertLessThan((int) $end, (int) $start, 'the translation location must come before location /api');

        return substr($nginx, (int) $start, (int) $end - (int) $start);
    }

    private function hashedPattern(): string
    {
        $this->assertSame(1, preg_match('/location ~ "([^"]+)" \{/', $this->spaLocation(), $m));

        return '#'.$m[1].'#';
    }

    public function test_hashed_files_get_a_long_immutable_cache_and_never_fall_back_to_index_html(): void
    {
        $spa = $this->spaLocation();

        $this->assertSame(1, substr_count($spa, 'add_header Cache-Control "public, max-age=31536000, immutable";'));
        // Without =404 a missing hashed file would be answered by index.html
        // through the SPA fallback, and that answer would be cached for a year.
        $this->assertStringContainsString('try_files $uri =404;', $spa);
    }

    public function test_the_hashed_pattern_matches_only_names_with_a_content_hash(): void
    {
        $pattern = $this->hashedPattern();

        $hashed = [
            '/js/chunk-vendors.a4779943.js',
            '/js/app.7c74e511.js',
            '/css/app.35bbb0e3.css',
            '/fonts/materialdesignicons-webfont.1d7bcee1.woff2',
            '/img/logo.0a1b2c3d.svg',
            '/assets/AcceptInviteView-fYXvAhej.js',
            '/assets/AdvancedPageLayout-BMSCX7-_.js',
        ];
        foreach ($hashed as $path) {
            $this->assertSame(1, preg_match($pattern, $path), "$path should be cached as immutable");
        }

        $unhashed = [
            '/',
            '/index.html',
            '/index-seo.html',
            '/dashboard',
            '/tinymce/tinymce.min.js',
            '/tinymce/skins/ui/oxide/skin.min.css',
            '/favicon.ico',
            '/assets/img/flags/AD.png',
            '/js/chunk-vendors.js',
            '/js/app.a4779943.js.map',
            '/js/sub/app.a4779943.js',
            '/assets/sub/View-fYXvAhej.js',
            '/api/admin/home',
            '/api/admin/en/translation.json',
        ];
        foreach ($unhashed as $path) {
            $this->assertSame(0, preg_match($pattern, $path), "$path must not be cached as immutable");
        }
    }

    public function test_index_html_is_revalidated(): void
    {
        $nginx = $this->nginx();

        $this->assertStringContainsString('map $uri $panelalpha_spa_cache_control {', $nginx);
        $this->assertMatchesRegularExpression('#~\^/index\(-seo\)\?\\\\\.html\$\s+"no-cache";#', $nginx);
        $this->assertStringNotContainsString('/locales/', $nginx);
        $this->assertMatchesRegularExpression('#default\s+"";#', $nginx);
        $this->assertStringContainsString('add_header Cache-Control $panelalpha_spa_cache_control;', $this->spaLocation());
    }

    public function test_gzip_settings_and_cache_headers_stay_in_the_spa_location(): void
    {
        $nginx = $this->nginx();
        $spa = $this->spaLocation();

        $translation = $this->translationLocation();

        // One gzip_types in the SPA location and one in the translation location.
        $this->assertSame(2, substr_count($nginx, 'gzip_types '));
        $this->assertStringContainsString('gzip_types ', $spa);
        $this->assertStringContainsString('gzip_vary on;', $spa);
        $this->assertSame(1, substr_count($translation, 'gzip_types '));
        $this->assertStringContainsString('gzip_types application/json;', $translation);
        $this->assertStringContainsString('gzip_vary on;', $translation);
        $this->assertStringContainsString('gzip_comp_level 5;', $translation);
        $this->assertStringContainsString('gzip_min_length 1024;', $translation);

        // Laravel sends no-cache and the ETag for the texts; nginx adds nothing.
        $this->assertStringNotContainsString('Cache-Control', $translation);
        // Same upstream as the /api location (which adds the /api path).
        $this->assertSame(1, preg_match('~proxy_pass (http://[^;/]+);~', $translation, $upstream));
        $this->assertStringContainsString('proxy_pass '.$upstream[1].'/api;', $this->nginx());

        // /api, /mcp and /ws keep their own caching and compression.
        $rest = substr($nginx, (int) strpos($nginx, 'location /api {'));
        $this->assertStringNotContainsString('Cache-Control', $rest);
        $this->assertStringNotContainsString('gzip_', $rest);
    }

    public function test_the_translation_location_matches_only_the_admin_translation_route(): void
    {
        $this->assertSame(1, preg_match('/location ~ (\S+) \{/', $this->translationLocation(), $m));
        $pattern = '#'.$m[1].'#';

        foreach (['/api/admin/en/translation.json', '/api/admin/pt_BR/translation.json'] as $path) {
            $this->assertSame(1, preg_match($pattern, $path), "$path should use the translation location");
        }

        foreach ([
            '/api/admin/translation.json',
            '/api/admin/en/translation.json/x',
            '/api/admin/en/sub/translation.json',
            '/api/admin/en/other.json',
            '/api/admin/home',
            '/api/en/translation.json',
            '/locales/en/translation.json',
        ] as $path) {
            $this->assertSame(0, preg_match($pattern, $path), "$path must not use the translation location");
        }
    }

}
