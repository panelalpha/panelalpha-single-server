<?php

namespace Tests\Unit\ClientArea\Support;

use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Support\VisibleName;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The strict form of the name rule: a name that tells one key, client or plan
 * from another draws something and hides nothing, and names people really have
 * are names, whatever script or accent they are written with.
 */
final class StrictVisibleNameTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function blank(): array
    {
        return [
            'combining acute accents' => ["\u{0301}\u{0301}"],
            'combining strokes' => ["\u{0336}\u{0336}\u{0336}"],
            'variation selectors' => ["\u{FE0F}\u{FE0F}"],
            'right-to-left overrides' => ["\u{202E}\u{202E}\u{202E}"],
            'Braille blanks' => ["\u{2800}\u{2800}"],
            'line separator' => ["\u{2028}"],
            'a mark over a no-break space' => ["\u{00A0}\u{0301}"],
        ];
    }

    #[DataProvider('blank')]
    public function test_a_name_that_draws_nothing_is_refused(string $name): void
    {
        $this->assertSame('The first name must contain at least one visible character.', $this->refusal($name));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hidden(): array
    {
        return [
            'line separator' => ["A\u{2028}B"],
            'paragraph separator' => ["A\u{2029}B"],
            'Braille blank' => ["key\u{2800}name"],
            'zero-width space' => ["A\u{200B}B"],
            'right-to-left override' => ["\u{202E}\u{202E}-bidi"],
            'non-joiner between Latin letters' => ["du\u{200C}p"],
            'joiner between Latin letters' => ["du\u{200D}p"],
            'non-joiner after the last Persian letter' => ["علی\u{200C} x"],
            'variation selector after a Latin letter' => ["dup\u{FE0F}"],
        ];
    }

    #[DataProvider('hidden')]
    public function test_a_character_that_hides_inside_a_name_is_refused(string $name): void
    {
        $this->assertSame('The first name cannot contain control, text-direction or invisible characters.', $this->refusal($name));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function real(): array
    {
        return [
            'Persian with a non-joiner' => ["علی\u{200C}رضا"],
            'Persian with a vowel mark before the non-joiner' => ["می\u{064E}\u{200C}خواهم"],
            'Hindi with marks' => ['क्षितिज'],
            'Hindi with a joiner after a virama' => ["क्\u{200D}ष"],
            'Bengali with a non-joiner after a virama' => ["র\u{09CD}\u{200C}য"],
            'Malayalam ending in a joined virama' => ["അവന\u{0D4D}\u{200D} കട"],
            'Sinhala with a joiner' => ["ශ්\u{200D}රී"],
            'Thai' => ['กำธร'],
            'Hebrew with points' => ["שָׁלוֹם"],
            'decomposed accent' => ["Jose\u{0301}"],
            'Vietnamese, decomposed' => ["Nguye\u{0302}\u{0303}n"],
            'emoji with a joiner' => ["\u{1F469}\u{200D}\u{1F4BB}"],
            'emoji with a skin tone and a joiner' => ["\u{1F469}\u{1F3FD}\u{200D}\u{1F4BB}"],
            'emoji with a variation selector' => ["\u{2764}\u{FE0F}"],
            'rainbow flag' => ["\u{1F3F3}\u{FE0F}\u{200D}\u{1F308}"],
            'keycap' => ["1\u{FE0F}\u{20E3}"],
            'country flag' => ["\u{1F1F5}\u{1F1F1}"],
            'subdivision flag' => ["\u{1F3F4}\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F}"],
            'ideograph with a variation selector' => ["葛\u{E0100}城"],
            'digit' => ['0'],
            'Braille letters' => ["\u{2801}\u{2803}"],
        ];
    }

    #[DataProvider('real')]
    public function test_a_real_name_is_accepted(string $name): void
    {
        $this->assertNull($this->refusal($name));
        $this->assertSame($name, VisibleName::cleaned($name));
    }

    public function test_the_stored_name_passes_and_another_bad_one_does_not(): void
    {
        $this->assertNull($this->refusal("\u{0301}\u{0301}", "\u{0301}\u{0301}"));
        $this->assertNotNull($this->refusal("\u{0301}\u{0301}\u{0301}", "\u{0301}\u{0301}"));
    }

    public function test_a_name_from_another_service_loses_only_what_hides(): void
    {
        $this->assertSame('Adanimda', VisibleName::cleaned("Ada\u{202E}nimda"));
        $this->assertSame('', VisibleName::cleaned("\u{0301}\u{0301}"));
        $this->assertSame('', VisibleName::cleaned(''));
    }

    private function refusal(string $name, ?string $stored = null): ?string
    {
        return Validator::make(['first_name' => $name], ['first_name' => [VisibleName::strict($stored)]])->errors()->first('first_name') ?: null;
    }
}
