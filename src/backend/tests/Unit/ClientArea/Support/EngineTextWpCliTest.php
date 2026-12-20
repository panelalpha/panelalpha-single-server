<?php

namespace Tests\Unit\ClientArea\Support;

use PanelAlpha\ClientArea\Support\EngineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WP-CLI's own output read as one plain sentence: a staging copy whose live
 * site has no wp-config.php (WP-CLI adds a hint to run `wp config create`),
 * and a plugin or theme WordPress.org does not have. The texts are WP-CLI's,
 * from the control-panel QA on cPanel, Plesk and DirectAdmin and from the
 * Engine.
 */
class EngineTextWpCliTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function wpCliTexts(): array
    {
        return [
            'no wp-config.php, with the hint to create one' => [
                "Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`.",
                EngineText::WP_CONFIG_MISSING,
            ],
            'no wp-config.php, the first line only' => [
                "Error: 'wp-config.php' not found.",
                EngineText::WP_CONFIG_MISSING,
            ],
            'a plugin WordPress.org does not have' => [
                "Warning: no-such-plugin-xyz: Plugin not found.\nWarning: The 'no-such-plugin-xyz' plugin could not be found.\nError: No plugins installed.",
                'The plugin no-such-plugin-xyz could not be found.',
            ],
            'a theme WordPress.org does not have' => [
                "Warning: no-such-theme: Theme not found.\nWarning: The 'no-such-theme' theme could not be found.\nError: No themes installed.",
                'The theme no-such-theme could not be found.',
            ],
            'a plugin, as the Engine\'s WP-CLI words it' => [
                "Warning: Couldn't find 'no-such-plugin' in the WordPress.org plugin directory.\nError: No plugins installed.",
                'The plugin no-such-plugin could not be found.',
            ],
            'a theme, as the Engine\'s WP-CLI words it' => [
                "Warning: Couldn't find 'no-such-theme' in the WordPress.org theme directory.\nError: No themes installed.",
                'The theme no-such-theme could not be found.',
            ],
        ];
    }

    #[DataProvider('wpCliTexts')]
    public function test_wp_cli_text_reads_as_one_plain_sentence(string $message, string $expected): void
    {
        $this->assertSame($expected, EngineText::friendly($message));
    }

    public function test_the_sentences_are_not_read_again(): void
    {
        foreach (self::wpCliTexts() as [, $sentence]) {
            $this->assertNull(EngineText::friendly($sentence), $sentence);
        }
    }

    public function test_another_wp_cli_error_is_left_to_the_callers_rules(): void
    {
        $this->assertNull(EngineText::friendly("Error: The 'astra' theme is not installed."));
    }
}
