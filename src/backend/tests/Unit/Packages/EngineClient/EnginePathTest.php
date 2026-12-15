<?php

namespace Tests\Unit\Packages\EngineClient;

use PanelAlpha\EngineClient\EnginePath;
use PanelAlpha\EngineClient\Exceptions\InvalidEnginePathException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see EnginePath}: no value in an Engine request path may lead out of the
 * place it names, at any level of percent-encoding; a value is one name
 * ({@see EnginePath::isName()}) when it has no `/` at all.
 */
final class EnginePathTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function safe(): array
    {
        return [
            'a project path' => ['projects/alice/wp/options/siteurl'],
            'a leading slash' => ['/projects/alice'],
            'a domain' => ['projects/alice/domains/shop.example.com'],
            'a single-file plugin' => ['projects/alice/wp/plugins/hello.php'],
            'dots inside a name' => ['projects/alice/wp/options/a..b'],
            'an encoded space' => ['projects/alice/wp/options/my%20option'],
            'a plugin file, its slash encoded' => ['projects/alice/wp/plugins/akismet%2Fakismet.php'],
            'a query string with slashes' => ['projects/alice/files/exists?path=../a/b'],
            'the API root' => [''],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafe(): array
    {
        return [
            'a parent segment' => ['projects/alice/backups/..'],
            'a current segment' => ['projects/alice/./settings'],
            'an encoded parent' => ['projects/alice/wp/options/%2E%2E'],
            'a double-encoded parent' => ['projects/alice/wp/options/%252E%252E'],
            'an encoded slash to another project' => ['projects/alice/wp/options/..%2F..%2F..%2Fbob'],
            'an encoded slash before a parent' => ['projects/alice/wp/options/a%2F..'],
            'an encoded empty part' => ['projects/alice/wp/options/a%2F%2Fb'],
            'a backslash' => ['projects/alice/wp/options/a\\b'],
            'an encoded backslash' => ['projects/alice/wp/options/a%5Cb'],
            'an empty segment' => ['projects/alice/domains//tunnels'],
            'a control character' => ['projects/alice/wp/options/a%0Ab'],
        ];
    }

    #[DataProvider('safe')]
    public function test_a_path_naming_one_thing_per_segment_is_sent_as_it_is(string $path): void
    {
        $this->assertSame($path, EnginePath::checked($path));
    }

    #[DataProvider('unsafe')]
    public function test_a_segment_that_could_lead_elsewhere_is_refused(string $path): void
    {
        $this->expectException(InvalidEnginePathException::class);

        EnginePath::checked($path);
    }

    public function test_a_tool_argument_is_one_name(): void
    {
        $this->assertTrue(EnginePath::isName('shop.example.com'));
        $this->assertTrue(EnginePath::isName('my option'));
        $this->assertFalse(EnginePath::isName('akismet/akismet.php'));
        $this->assertFalse(EnginePath::isName('..'));
        $this->assertFalse(EnginePath::isName('%2E%2E'));
        $this->assertFalse(EnginePath::isName(''));
    }
}
