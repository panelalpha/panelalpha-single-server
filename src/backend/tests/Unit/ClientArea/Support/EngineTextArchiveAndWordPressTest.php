<?php

namespace Tests\Unit\ClientArea\Support;

use PanelAlpha\ClientArea\Support\EngineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two Engine refusals, each read as one plain sentence: an archive its own tool
 * cannot read (the Engine appends unzip's or tar's output) and WP-CLI finding
 * no WordPress (its text names the project's home path).
 */
class EngineTextArchiveAndWordPressTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function refusals(): array
    {
        $archive = 'The archive is empty, damaged or not a .zip or .tar.gz archive. Create the archive again and upload it.';

        return [
            'zip unzip cannot read' => [
                'Could not read corrupt.zip: the file is empty, damaged or not a .zip archive. Create the .zip archive again and upload it. unzip said: [corrupt.zip] End-of-central-directory signature not found. zipinfo: cannot find zipfile directory in one of corrupt.zip',
                $archive,
            ],
            'tar.gz tar cannot read' => [
                'Could not read site.tar.gz: the file is empty, damaged or not a .tar.gz archive. Create the .tar.gz archive again and upload it. tar said: gzip: stdin: not in gzip format',
                $archive,
            ],
            'a failed deploy of an unreadable zip' => [
                'Deploy failed: Could not read site.zip: the file is empty, damaged or not a .zip archive. Create the .zip archive again and upload it.',
                $archive,
            ],
            'WP-CLI finds no WordPress' => [
                "Error: This does not seem to be a WordPress installation.\nThe used path is: /home/site1/public_html/\nPass --path=`path/to/wordpress` or run `wp core download`.",
                'This project is not a WordPress installation.',
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function test_the_refusal_reads_as_one_plain_sentence(string $message, string $expected): void
    {
        $this->assertSame($expected, EngineText::friendly($message));
    }

    public function test_the_sentences_are_not_matched_again(): void
    {
        foreach (self::refusals() as [, $sentence]) {
            $this->assertNull(EngineText::friendly($sentence), $sentence);
        }
    }
}
