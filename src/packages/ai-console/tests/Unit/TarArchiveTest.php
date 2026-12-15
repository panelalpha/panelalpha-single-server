<?php

namespace Tests\AiConsole\Unit;

use PanelAlpha\AiConsole\Skills\SkillsSyncException;
use PanelAlpha\AiConsole\Skills\TarArchive;
use PharData;
use PHPUnit\Framework\TestCase;

/**
 * The tar reader of the skills sync: the entries of an archive written by
 * another tool (PHP's own ustar writer, with the prefix field for a long
 * path), pax long paths and a damaged header.
 */
final class TarArchiveTest extends TestCase
{
    public function test_it_reads_an_archive_written_by_phar_with_a_long_path_in_the_prefix(): void
    {
        $file = sys_get_temp_dir().'/tar-archive-test-'.bin2hex(random_bytes(6)).'.tar';
        $long = 'panelalpha-agent-skills-abcdef0/panel/skills/'.str_repeat('a', 60).'/nested/deeper/SKILL.md';
        $phar = new PharData($file);
        $phar->addFromString('panelalpha-agent-skills-abcdef0/panel/skills/deploy-app/SKILL.md', "---\nname: deploy-app\n---\n");
        $phar->addFromString($long, 'long');
        unset($phar);

        try {
            $entries = [...TarArchive::entries((string) file_get_contents($file))];
        } finally {
            @unlink($file);
        }

        $files = array_column(array_filter($entries, static fn (array $entry): bool => $entry['type'] === 'file'), 'data', 'path');
        $this->assertSame("---\nname: deploy-app\n---\n", $files['panelalpha-agent-skills-abcdef0/panel/skills/deploy-app/SKILL.md']);
        $this->assertSame('long', $files[$long]);
    }

    public function test_a_pax_header_names_the_next_entry_and_a_symlink_carries_no_data(): void
    {
        $long = 'root/panel/skills/'.str_repeat('b', 120).'/SKILL.md';
        $record = ' path='.$long."\n";
        $size = strlen($record) + strlen((string) (strlen($record) + 3));
        $pax = $size.$record;
        $tar = $this->entry('pax_global_header', "52 comment=".str_repeat('a', 40)."\n", 'g')
            .$this->entry('PaxHeaders/x', $pax, 'x')
            .$this->entry('truncated-name', 'pax data')
            .$this->entry('root/panel/skills/linked/SKILL.md', '', '2', '/etc/passwd')
            .str_repeat("\0", 1024);

        $entries = [...TarArchive::entries($tar)];

        $this->assertSame([
            ['path' => $long, 'type' => 'file', 'size' => 8, 'data' => 'pax data'],
            ['path' => 'root/panel/skills/linked/SKILL.md', 'type' => 'symlink', 'size' => 0, 'data' => ''],
        ], $entries);
    }

    public function test_a_damaged_header_or_a_cut_archive_is_refused(): void
    {
        $entry = $this->entry('root/a.txt', 'hello');

        try {
            [...TarArchive::entries(substr_replace($entry, 'X', 10, 1))];
            $this->fail('A damaged header was read.');
        } catch (SkillsSyncException $e) {
            $this->assertSame('The skills archive is damaged (a header checksum does not match).', $e->getMessage());
        }

        $this->expectException(SkillsSyncException::class);
        $this->expectExceptionMessage('The skills archive is damaged (an entry runs past its end).');
        [...TarArchive::entries(substr($entry, 0, 515))];
    }

    private function entry(string $path, string $data = '', string $type = '0', string $link = ''): string
    {
        $header = str_pad(substr($path, 0, 100), 100, "\0")."0000644\0"."0000000\0"."0000000\0"
            .str_pad(decoct(strlen($data)), 11, '0', STR_PAD_LEFT)."\0"
            .str_pad(decoct(1_764_000_000), 11, '0', STR_PAD_LEFT)."\0"
            .'        '.$type.str_pad($link, 100, "\0")."ustar\0".'00'.str_repeat("\0", 235);
        $header = str_pad($header, 512, "\0");
        $sum = array_sum(array_map('intval', unpack('C*', $header) ?: []));
        $header = substr_replace($header, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT)."\0 ", 148, 8);

        return $header.str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
    }
}
