<?php

namespace Tests\Unit\ClientArea\Onboarding;

use PanelAlpha\ClientArea\Onboarding\WordPressPhpCompatibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which WordPress releases run on a PHP version, after WordPress's own
 * compatibility table.
 */
final class WordPressPhpCompatibilityTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function pairs(): array
    {
        return [
            '4.7 on PHP 8.4' => ['4.7.40', '8.4', false],
            '6.6 on PHP 8.4' => ['6.6.2', '8.4', false],
            '6.7 on PHP 8.4' => ['6.7', '8.4', true],
            '6.7.1 on PHP 8.4.3' => ['6.7.1', '8.4.3', true],
            '5.6 on PHP 8.0' => ['5.6', '8.0', true],
            '5.5 on PHP 8.0' => ['5.5.15', '8.0', false],
            'a PHP newer than the table takes its newest row' => ['7.1', '8.9', false],
            'a PHP older than the table runs every release' => ['4.0', '7.0', true],
        ];
    }

    #[DataProvider('pairs')]
    public function test_a_release_runs_on_a_php_version_from_its_minimum_on(string $wordpress, string $php, bool $runs): void
    {
        $this->assertSame($runs, WordPressPhpCompatibility::runsOn($wordpress, $php));
    }

    public function test_the_oldest_release_is_named_for_a_php_version(): void
    {
        $this->assertSame('6.7', WordPressPhpCompatibility::oldestWordPressFor('8.4'));
        $this->assertNull(WordPressPhpCompatibility::oldestWordPressFor('5.6'));
    }
}
