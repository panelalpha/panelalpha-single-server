<?php

namespace Tests\Feature\ClientArea\Hosting;

use PanelAlpha\ClientArea\Hosting\EnvFileMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The masked env file the browser gets, and the save that puts the stored
 * values back. Lines are read as the Client Area's editor reads them
 * (`env-vars.ts`): quotes, `export`, inline comments, multi-line quoted values.
 */
class EnvFileMaskTest extends TestCase
{
    private const string M = EnvFileMask::MASK;

    public function test_every_non_empty_value_is_masked_and_the_rest_of_the_line_stays(): void
    {
        $file = "# database\nDB_PASSWORD=fake-db-pass\nexport API_TOKEN=\"fake token\" # rotate monthly\nEMPTY=\nQUOTED_EMPTY=\"\"\nSINGLE='fake-single'\nnot a variable\n";

        $this->assertSame(
            "# database\nDB_PASSWORD=".self::M."\nexport API_TOKEN=".self::M." # rotate monthly\nEMPTY=\nQUOTED_EMPTY=\"\"\nSINGLE=".self::M."\nnot a variable\n",
            EnvFileMask::mask($file),
        );
    }

    public function test_a_multi_line_value_becomes_one_masked_line(): void
    {
        $file = "BEFORE=a\nCERT=\"-----BEGIN FAKE-----\nfake-line-2\n-----END FAKE-----\"\nAFTER=b";

        $masked = EnvFileMask::mask($file);

        $this->assertSame('BEFORE='.self::M."\nCERT=".self::M."\nAFTER=".self::M, $masked);
        $this->assertStringNotContainsString('fake-line-2', $masked);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function files(): iterable
    {
        yield 'plain' => ["A=fake-a\nB=fake-b\n"];
        yield 'no trailing newline' => ["A=fake-a\nB=fake-b"];
        yield 'crlf' => ["A=fake-a\r\n# note\r\nB=\"fake b\"\r\n"];
        yield 'export, comments and quotes' => ["export A='fake-a' # keep\n\n# c\nB=\"fake \\\"b\\\"\"\nC=fake-c #x\n"];
        yield 'multi-line' => ["A=fake-a\nCERT=\"fake-1\nfake-2\"\nB=fake-b\n"];
        yield 'multi-line crlf' => ["A=fake-a\r\nCERT='fake-1\r\nfake-2'\r\nB=fake-b\r\n"];
        yield 'a key twice' => ["A=first\nB=fake-b\nA=second\n"];
    }

    #[DataProvider('files')]
    public function test_saving_the_masked_file_unchanged_writes_the_stored_file(string $file): void
    {
        $this->assertSame($file, EnvFileMask::unmask(EnvFileMask::mask($file), $file));
    }

    public function test_a_changed_value_is_written_and_the_masked_ones_are_kept(): void
    {
        $stored = "A=fake-a\nexport B=\"fake b\" # note\nC=fake-c\n";
        $submitted = "A=".self::M."\nexport B=".self::M." # note\nC=fake-new-c\nD=fake-d\n";

        $this->assertSame("A=fake-a\nexport B=\"fake b\" # note\nC=fake-new-c\nD=fake-d\n", EnvFileMask::unmask($submitted, $stored));
    }

    public function test_a_key_defined_twice_keeps_each_line_in_order(): void
    {
        $stored = "A=first\nA=second\n";

        $this->assertSame("A=first\nA=second\n", EnvFileMask::unmask('A='.self::M."\nA=".self::M."\n", $stored));
        $this->assertSame("A=fake-new\nA=second\n", EnvFileMask::unmask("A=fake-new\nA=".self::M."\n", $stored));
    }

    public function test_a_text_without_masks_is_written_as_it_is(): void
    {
        $this->assertSame("A=new\n", EnvFileMask::unmask("A=new\n", "A=old\n"));
    }

    public function test_value_reads_one_variable_as_the_editor_does(): void
    {
        $file = "A=fake-a # note\nexport B=\"fake \\\"b\\\"\"\nCERT='fake-1\nfake-2'\nA=fake-a2\n";

        $this->assertSame('fake-a', EnvFileMask::value($file, 'A'));
        $this->assertSame('fake-a2', EnvFileMask::value($file, 'A', 1));
        $this->assertSame('fake "b"', EnvFileMask::value($file, 'B'));
        $this->assertSame("fake-1\nfake-2", EnvFileMask::value($file, 'CERT'));
        $this->assertNull(EnvFileMask::value($file, 'MISSING'));
    }

    public function test_changes_name_the_keys_only(): void
    {
        $this->assertSame(
            ['added' => ['D'], 'changed' => ['B'], 'removed' => ['C']],
            EnvFileMask::changes("A=1\nB=2\nC=3\n", "A=1\nB=fake-new\nD=4\n"),
        );
    }
}
