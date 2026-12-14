<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The paid panel's Client Area SEO index and `robots.txt` live on the data
 * volume (written by `settings:insert-seo-meta-tags`), while nginx serves the
 * Client Area from the image's dist: the entrypoint links both files into the
 * dist, or the saved SEO settings never reach a page and `/robots.txt` answers
 * the SPA's HTML.
 *
 * @see src/entrypoint.sh
 * @see src/config/nginx.conf
 */
final class SeoIndexBootstrapTest extends TestCase
{
    private const string START = '# --- seo meta tags: start ---';

    private const string END = '# --- seo meta tags: end ---';

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            exec('rm -rf '.escapeshellarg($this->root));
        }

        parent::tearDown();
    }

    public function test_the_written_index_and_robots_are_linked_into_the_dist(): void
    {
        $run = $this->runBlock(paid: true, fail: false);

        $this->assertSame(0, $run['code'], $run['output']);
        $this->assertStringContainsString('[bootstrap] Client Area SEO index written', $run['output']);
        foreach (['index-seo.html', 'robots.txt'] as $name) {
            $link = $this->root.'/dist/'.$name;
            $this->assertTrue(is_link($link), "$name is not linked into the dist");
            $this->assertSame($this->root.'/data/laravel/app/client-area/'.$name, readlink($link));
        }
        $this->assertSame("User-agent: *\nDisallow: /\n", file_get_contents($this->root.'/dist/robots.txt'));
        $this->assertStringContainsString('<!-- SEO Meta Tags -->', (string) file_get_contents($this->root.'/dist/index-seo.html'));
    }

    public function test_a_failed_write_leaves_no_seo_index_to_serve(): void
    {
        $run = $this->runBlock(paid: true, fail: true);

        $this->assertSame(0, $run['code'], $run['output']);
        $this->assertStringContainsString('could not be written - the dist index.html is served', $run['output']);
        // The link dangles, which nginx's try_files takes as no file.
        $this->assertFileDoesNotExist($this->root.'/dist/index-seo.html');
    }

    public function test_community_links_nothing(): void
    {
        $run = $this->runBlock(paid: false, fail: false);

        $this->assertSame(0, $run['code'], $run['output']);
        $this->assertSame(['index.html'], array_values(array_diff((array) scandir($this->root.'/dist'), ['.', '..'])));
    }

    public function test_nginx_answers_robots_txt_from_the_dist_without_the_spa_fallback(): void
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));

        $this->assertSame(1, preg_match('/location = \/robots\.txt \{(.*?)\n        \}/s', $nginx, $m));
        $this->assertStringContainsString('root $panelalpha_spa_root;', $m[1]);
        $this->assertStringContainsString('try_files $uri =404;', $m[1]);
        $this->assertStringNotContainsString('index.html', $m[1]);
    }

    /**
     * The block run with a stub `php` that writes (or fails to write) the two files.
     *
     * @return array{code: int, output: string}
     */
    private function runBlock(bool $paid, bool $fail): array
    {
        $script = (string) file_get_contents(base_path('../entrypoint.sh'));
        $this->assertSame(1, preg_match('/'.preg_quote(self::START, '/').'(.*?)'.preg_quote(self::END, '/').'/s', $script, $matches));

        $this->root = sys_get_temp_dir().'/panelalpha-seo-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/bin', 0777, true);
        mkdir($this->root.'/dist', 0777, true);
        mkdir($this->root.'/backend/vendor/panelalpha', 0777, true);
        if ($paid) {
            mkdir($this->root.'/backend/vendor/panelalpha/admin-area-controller');
        }
        file_put_contents($this->root.'/dist/index.html', '<title>PanelAlpha</title>');
        file_put_contents($this->root.'/bin/php', <<<'SH'
#!/bin/bash
[[ "$1 $2" == "artisan settings:insert-seo-meta-tags" ]] || exit 2
[[ -n "$PANELALPHA_TEST_FAIL" ]] && exit 1
dir="$PANELALPHA_DATA_ROOT/laravel/app/client-area"
mkdir -p "$dir"
printf '<!-- SEO Meta Tags --><title>Acme</title>' > "$dir/index-seo.html"
printf 'User-agent: *\nDisallow: /\n' > "$dir/robots.txt"
SH);
        chmod($this->root.'/bin/php', 0755);
        file_put_contents($this->root.'/fragment.sh', "#!/bin/bash\nset -e\n".$matches[1]);

        $inherited = getenv();
        $environment = array_merge(is_array($inherited) ? $inherited : [], [
            'PATH' => $this->root.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
            'PANELALPHA_BACKEND_ROOT' => $this->root.'/backend',
            'PANELALPHA_DATA_ROOT' => $this->root.'/data',
            'PANELALPHA_CLIENT_AREA_DIST' => $this->root.'/dist',
            'PANELALPHA_TEST_FAIL' => $fail ? '1' : '',
        ]);

        $pipes = [];
        $process = proc_open(['bash', $this->root.'/fragment.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output];
    }
}
