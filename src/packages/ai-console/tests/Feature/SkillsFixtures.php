<?php

namespace Tests\AiConsole\Feature;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PanelAlpha\AiConsole\Skills\SkillsSync;
use PanelAlpha\AiConsole\Skills\SyncResult;

/**
 * A fake GitHub for the skills sync: the API answers the commit `main`
 * points at (`$githubSha`), codeload the archive of a commit
 * (`$githubArchives`), built here as GitHub builds it (a pax global header,
 * one `<owner>-<repo>-<sha7>/` folder, ustar entries). The synced, bundled
 * and custom skills live in a scratch directory of the test.
 */
trait SkillsFixtures
{
    protected string $skillsRoot = '';

    /** What `GET /repos/{repo}/commits/{ref}` answers; null: 404. */
    protected ?string $githubSha = null;

    /** @var array<string, string|int> sha => the tar.gz bytes, or an HTTP status */
    protected array $githubArchives = [];

    protected function setUpSkills(): void
    {
        $this->skillsRoot = sys_get_temp_dir().'/ai-console-skills-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->skillsRoot.'/bundled');
        config([
            'ai-console.skills.bundled' => $this->skillsRoot.'/bundled',
            'ai-console.skills.paths' => [$this->skillsRoot.'/custom'],
            'ai-console.skills.remote.enabled' => true,
            'ai-console.skills.remote.repository' => 'panelalpha/agent-skills',
            'ai-console.skills.remote.ref' => 'main',
            'ai-console.skills.remote.path' => 'panel/skills',
            'ai-console.skills.remote.token' => null,
            'ai-console.skills.remote.storage' => $this->skillsRoot.'/remote',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            // Defensive (not an Engine shape): GitHub answers the commit a branch points at as the bare SHA
            // External: https://docs.github.com/en/rest/commits/commits#get-a-commit (Accept: application/vnd.github.sha)
            'api.github.com/*' => fn (): PromiseInterface => $this->githubCommit(),
            // Defensive (not an Engine shape): GitHub's source archive of a commit (tar.gz, one top folder)
            // External: https://docs.github.com/en/repositories/working-with-files/using-files/downloading-source-code-archives
            'codeload.github.com/*' => fn (Request $request): PromiseInterface => $this->githubArchive($request),
        ]);
    }

    protected function tearDownSkills(): void
    {
        if ($this->skillsRoot !== '' && is_dir($this->skillsRoot)) {
            File::deleteDirectory($this->skillsRoot);
        }
    }

    private function githubCommit(): PromiseInterface
    {
        return $this->githubSha === null
            // Defensive (not an Engine shape): GitHub's 404 for a branch that does not exist
            // External: https://docs.github.com/en/rest/commits/commits#get-a-commit
            ? Http::response(['message' => 'No commit found for SHA: main'], 404)
            // Defensive (not an Engine shape): the bare SHA (`application/vnd.github.sha`)
            // External: https://docs.github.com/en/rest/commits/commits#get-a-commit
            : Http::response($this->githubSha, 200, ['Content-Type' => 'application/vnd.github.sha']);
    }

    private function githubArchive(Request $request): PromiseInterface
    {
        $sha = basename($request->url());
        $archive = $this->githubArchives[$sha] ?? 404;

        return is_int($archive)
            // Defensive (not an Engine shape): codeload's error for an archive it cannot serve
            // External: https://docs.github.com/en/repositories/working-with-files/using-files/downloading-source-code-archives
            ? Http::response('error', $archive)
            // Defensive (not an Engine shape): the archive bytes
            // External: https://docs.github.com/en/repositories/working-with-files/using-files/downloading-source-code-archives
            : Http::response($archive, 200, ['Content-Type' => 'application/x-gzip']);
    }

    /** A commit id made of one repeated hex digit. */
    protected function sha(string $digit): string
    {
        return str_repeat($digit, 40);
    }

    protected function skillFile(string $name, string $description, string $body = 'Follow these steps.'): string
    {
        return "---\nname: {$name}\ndescription: {$description}\n---\n\n# {$name}\n\n{$body}\n";
    }

    /**
     * The archive of a commit: regular files by their path in the repository,
     * plus raw entries (from tarEntry(), path given in full).
     *
     * @param  array<string, string>  $files
     * @param  list<string>  $raw
     */
    protected function archive(string $sha, array $files, array $raw = []): string
    {
        $root = 'panelalpha-agent-skills-'.substr($sha, 0, 7).'/';
        $tar = $this->tarEntry('pax_global_header', "52 comment={$sha}\n", 'g');
        $tar .= $this->tarEntry($root, '', '5');
        $folders = [];
        foreach (array_keys($files) as $path) {
            for ($folder = dirname($path); $folder !== '.'; $folder = dirname($folder)) {
                $folders[$folder] = true;
            }
        }
        ksort($folders);
        foreach (array_keys($folders) as $folder) {
            $tar .= $this->tarEntry($root.$folder.'/', '', '5');
        }
        foreach ($files as $path => $data) {
            $tar .= $this->tarEntry($root.$path, $data);
        }
        foreach ($raw as $entry) {
            $tar .= $entry;
        }

        return (string) gzencode($tar.str_repeat("\0", 1024));
    }

    /** The root folder GitHub gives the archive of a commit. */
    protected function archiveRoot(string $sha): string
    {
        return 'panelalpha-agent-skills-'.substr($sha, 0, 7).'/';
    }

    /** One ustar entry (`0` file, `2` symlink, `5` folder, `g`/`x` pax). */
    protected function tarEntry(string $path, string $data = '', string $type = '0', string $link = ''): string
    {
        $header = str_pad(substr($path, 0, 100), 100, "\0")
            ."0000644\0"
            ."0000000\0"
            ."0000000\0"
            .str_pad(decoct(strlen($data)), 11, '0', STR_PAD_LEFT)."\0"
            .str_pad(decoct(1_764_000_000), 11, '0', STR_PAD_LEFT)."\0"
            .'        '
            .$type
            .str_pad($link, 100, "\0")
            ."ustar\0".'00'
            .str_repeat("\0", 32 + 32 + 8 + 8 + 155);
        $header = str_pad($header, 512, "\0");
        $sum = array_sum(array_map('intval', unpack('C*', $header) ?: []));
        $header = substr_replace($header, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT)."\0 ", 148, 8);

        return $header.str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
    }

    /** The skills the last sync installed: name => SKILL.md. */
    protected function installed(string $sha): array
    {
        $installed = [];
        foreach (glob($this->skillsRoot.'/remote/'.$sha.'/*/SKILL.md') ?: [] as $file) {
            $installed[basename(dirname($file))] = (string) file_get_contents($file);
        }

        return $installed;
    }

    protected function writeSkill(string $directory, string $name, string $description): void
    {
        File::ensureDirectoryExists($this->skillsRoot.'/'.$directory.'/'.$name);
        file_put_contents($this->skillsRoot.'/'.$directory.'/'.$name.'/SKILL.md', $this->skillFile($name, $description));
    }

    protected function sync(): SyncResult
    {
        return app(SkillsSync::class)->run();
    }
}
