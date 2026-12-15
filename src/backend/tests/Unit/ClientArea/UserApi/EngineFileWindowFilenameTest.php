<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\EngineFileWindow;
use PHPUnit\Framework\TestCase;

/**
 * The name `files/download` (MCP `file_download`) reads from the Engine's
 * `Content-Disposition` keeps an escaped quote (`\"`) and a trailing space.
 */
final class EngineFileWindowFilenameTest extends TestCase
{
    public function test_a_quoted_name_keeps_its_escaped_quotes_and_its_spaces(): void
    {
        $this->assertSame('h43dd"quote.txt', self::filename('attachment; filename="h43dd\"quote.txt"'));
        $this->assertSame('h43dd space ', self::filename('attachment; filename="h43dd space "'));
        $this->assertSame('back\\slash.txt', self::filename('attachment; filename="back\\\\slash.txt"'));
    }

    public function test_the_other_forms_still_read(): void
    {
        $this->assertSame('plain.txt', self::filename('attachment; filename=plain.txt'));
        $this->assertSame('żółw.txt', self::filename("attachment; filename=\"zolw.txt\"; filename*=utf-8''%C5%BC%C3%B3%C5%82w.txt"));
        $this->assertNull(self::filename('attachment'));
    }

    private static function filename(string $disposition): ?string
    {
        $method = new \ReflectionMethod(EngineFileWindow::class, 'filename');

        /** @var string|null */
        return $method->invoke(null, $disposition);
    }
}
