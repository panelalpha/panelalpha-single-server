<?php

namespace PanelAlpha\AiConsole\Skills;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Downloads the console's skills from GitHub (`ai-console:skills:sync`, hourly,
 * and Settings > AI Console > Check for updates).
 *
 * When the configured branch moved, it downloads the repository's archive at
 * that commit and keeps only `<path>/<name>/SKILL.md` files that pass
 * {@see self::check()}; a path that climbs out of the archive refuses all of it.
 * The new set is written next to the current one and the pointer switched in
 * one settings write. Any failure keeps the current set. A branch without the
 * folder is no failure: that commit is remembered so it is not downloaded again.
 *
 * No signature is checked.
 */
final class SkillsSync
{
    public const int MAX_SKILLS = 50;

    public const int MAX_SKILL_BYTES = 64 * 1024;

    /** The compressed archive, and the archive unpacked. */
    public const int MAX_ARCHIVE_BYTES = 10 * 1024 * 1024;

    public const int MAX_UNPACKED_BYTES = 50 * 1024 * 1024;

    /** A skill's folder name, as the front matter must name it. */
    public const string NAME_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,63}\z/';

    public const string API_URL = 'https://api.github.com';

    public const string ARCHIVE_URL = 'https://codeload.github.com';

    private const string LOCK = 'ai-console:skills-sync';

    public function __construct(private readonly RemoteSkills $remote) {}

    public function run(): SyncResult
    {
        if (! $this->remote->enabled()) {
            return new SyncResult(SyncResult::DISABLED, 'Skill updates from PanelAlpha are turned off.');
        }

        $lock = Cache::lock(self::LOCK, 300);
        if (! $lock->get()) {
            return new SyncResult(SyncResult::BUSY, 'A check for skill updates is already running.');
        }

        try {
            return $this->sync();
        } catch (Throwable $e) {
            $message = $e instanceof SkillsSyncException ? $e->getMessage() : 'The skills could not be updated: '.Str::limit($e->getMessage(), 300);
            Log::warning('AI Console skills sync failed; the current skills stay.', ['source' => $this->remote->source(), 'error' => $message]);
            $failure = ['checked_at' => now()->toIso8601String(), 'error' => $message];
            // The refused skills of the archive it read; a failure before reading one keeps the last list.
            if ($e instanceof SkillsSyncException && $e->rejected !== null) {
                $failure['rejected'] = $e->rejected;
            }
            $this->remote->record($failure);

            return new SyncResult(SyncResult::FAILED, $message);
        } finally {
            $lock->release();
        }
    }

    private function sync(): SyncResult
    {
        $invalid = $this->remote->invalidSource();
        if ($invalid !== null) {
            throw new SkillsSyncException($invalid);
        }

        $sha = $this->commit();
        $state = $this->remote->state();
        $source = $this->remote->source();

        if ($state['sha'] === $sha && $state['source'] === $source && is_dir($this->remote->storage().'/'.$sha)) {
            $this->remote->record(['checked_at' => now()->toIso8601String(), 'error' => null]);

            return new SyncResult(SyncResult::UNCHANGED, 'The skills are up to date ('.substr($sha, 0, 7).').', $sha);
        }

        $short = substr($sha, 0, 7);
        $unpublished = "Nothing is published in {$this->remote->path()} of {$this->remote->repository()} yet ({$short}); the current skills stay.";
        if ($state['unpublished'] === $sha.'@'.$source) {
            $this->remote->record(['checked_at' => now()->toIso8601String(), 'error' => null]);

            return new SyncResult(SyncResult::UNCHANGED, $unpublished, $sha);
        }

        $extracted = $this->extract($this->download($sha), $sha);
        if ($extracted === null) {
            Log::notice('AI Console skills sync: the repository has no skills folder yet; the current skills stay.', ['source' => $source, 'commit' => $sha]);
            $this->remote->record(['checked_at' => now()->toIso8601String(), 'error' => null, 'unpublished' => $sha.'@'.$source]);

            return new SyncResult(SyncResult::UNCHANGED, $unpublished, $sha);
        }
        [$skills, $rejected] = $extracted;
        $this->install($sha, $skills);

        $now = now()->toIso8601String();
        // The previous set stays on disk for a turn that already listed it.
        $previous = $state['sha'] !== $sha ? $state['sha'] : $state['previous'];
        $this->remote->record([
            'sha' => $sha,
            'previous' => $previous,
            'source' => $source,
            'synced_at' => $now,
            'checked_at' => $now,
            'error' => null,
            'rejected' => $rejected,
            'unpublished' => null,
        ]);
        $this->prune([$sha, $previous]);

        $count = count($skills);

        return new SyncResult(SyncResult::UPDATED, $count.' '.Str::plural('skill', $count).' installed from '.substr($sha, 0, 7).'.', $sha);
    }

    /** The commit the configured branch points at now. */
    private function commit(): string
    {
        $repository = $this->remote->repository();
        $ref = $this->remote->ref();

        try {
            $response = $this->github()
                ->accept('application/vnd.github.sha')
                ->get(self::API_URL.'/repos/'.$repository.'/commits/'.rawurlencode($ref));
        } catch (ConnectionException) {
            throw new SkillsSyncException('GitHub could not be reached.');
        }

        if ($response->status() === 404 || $response->status() === 422) {
            throw new SkillsSyncException("GitHub has no branch \"{$ref}\" in {$repository}.");
        }
        if ($response->status() === 403 || $response->status() === 429) {
            throw new SkillsSyncException('GitHub refused the request (rate limit); the next check tries again.');
        }
        if (! $response->successful()) {
            throw new SkillsSyncException("GitHub answered HTTP {$response->status()} for {$repository}.");
        }

        $sha = strtolower(trim($response->body()));
        if (preg_match(RemoteSkills::SHA_PATTERN, $sha) !== 1) {
            throw new SkillsSyncException('GitHub did not answer a commit for '.$repository.'.');
        }

        return $sha;
    }

    /** The repository's archive at that commit (tar, gzip-compressed). */
    private function download(string $sha): string
    {
        $limit = self::MAX_ARCHIVE_BYTES;

        try {
            $response = $this->github()
                ->timeout(60)
                ->withOptions([
                    // Stop a body larger than the limit while it arrives.
                    'progress' => static function (mixed $total, mixed $received) use ($limit): void {
                        if ((is_int($total) && $total > $limit) || (is_int($received) && $received > $limit)) {
                            throw new SkillsSyncException('The skills archive is larger than '.intdiv($limit, 1024 * 1024).' MB.');
                        }
                    },
                ])
                ->get(self::ARCHIVE_URL.'/'.$this->remote->repository().'/tar.gz/'.$sha);
        } catch (ConnectionException) {
            throw new SkillsSyncException('GitHub could not be reached.');
        }

        if (! $response->successful()) {
            throw new SkillsSyncException("GitHub answered HTTP {$response->status()} for the archive of ".substr($sha, 0, 7).'.');
        }
        $body = $response->body();
        if (strlen($body) > $limit) {
            throw new SkillsSyncException('The skills archive is larger than '.intdiv($limit, 1024 * 1024).' MB.');
        }

        $tar = @gzdecode($body, self::MAX_UNPACKED_BYTES);
        if ($tar === false) {
            throw new SkillsSyncException('The skills archive could not be unpacked.');
        }

        return $tar;
    }

    /**
     * The valid skills under the configured folder, and the ones refused;
     * null when the archive has no such folder.
     *
     * @return array{0: array<string, string>, 1: list<array{name: string, reason: string}>}|null  name => SKILL.md
     */
    private function extract(string $tar, string $sha): ?array
    {
        $folder = $this->remote->path().'/';
        $skills = [];
        $rejected = [];
        $seen = [];
        $found = false;

        foreach (TarArchive::entries($tar) as $entry) {
            $path = $entry['path'];
            if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/')
                || in_array('..', explode('/', $path), true)) {
                throw new SkillsSyncException('The skills archive holds an unsafe path; nothing was changed.');
            }

            // GitHub puts everything under one `<owner>-<repo>-<sha>/` folder.
            $slash = strpos($path, '/');
            $inner = $slash === false ? '' : substr($path, $slash + 1);
            if (! str_starts_with($inner, $folder)) {
                continue;
            }
            $found = true;
            $parts = explode('/', rtrim(substr($inner, strlen($folder)), '/'));
            if (count($parts) !== 2 || $parts[1] !== 'SKILL.md') {
                // Only a skill's SKILL.md is taken: no scripts, no other files.
                continue;
            }

            $name = $parts[0];
            $label = Str::limit($name, 80);
            if (isset($seen[$name])) {
                $rejected[] = ['name' => $label, 'reason' => 'It is in the archive twice.'];
                unset($skills[$name]);

                continue;
            }
            $seen[$name] = true;

            $reason = $this->check($name, $entry);
            if ($reason !== null) {
                $rejected[] = ['name' => $label, 'reason' => $reason];

                continue;
            }
            $skills[$name] = $entry['data'];
        }

        $short = substr($sha, 0, 7);
        if (! $found) {
            return null;
        }
        if ($skills === []) {
            throw new SkillsSyncException("No valid skill in {$this->remote->path()} at {$short}; nothing was changed.", $rejected);
        }
        if (count($skills) > self::MAX_SKILLS) {
            throw new SkillsSyncException('The repository has more than '.self::MAX_SKILLS." skills at {$short}; nothing was changed.", $rejected);
        }
        ksort($skills);

        return [$skills, $rejected];
    }

    /**
     * Why a `<name>/SKILL.md` entry is refused, or null when it is taken.
     *
     * @param  array{path: string, type: string, size: int, data: string}  $entry
     */
    private function check(string $name, array $entry): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return 'The folder name must be lowercase letters, digits and hyphens (at most 64).';
        }
        if ($entry['type'] !== 'file') {
            return 'SKILL.md is not a regular file (a link or a folder).';
        }
        if ($entry['size'] > self::MAX_SKILL_BYTES) {
            return 'SKILL.md is larger than '.intdiv(self::MAX_SKILL_BYTES, 1024).' KB.';
        }
        $content = $entry['data'];
        if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            return 'SKILL.md is not UTF-8 text.';
        }
        // The front matter laravel/ai's `Skill::fromDirectory()` reads.
        if (preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $content, $matches) !== 1) {
            return 'SKILL.md has no front matter.';
        }
        try {
            $front = Yaml::parse($matches[1]);
        } catch (ParseException) {
            return 'The front matter is not valid YAML.';
        }
        if (! is_array($front) || ($front['name'] ?? null) !== $name) {
            return 'The front matter\'s name must be the folder name.';
        }
        $description = $front['description'] ?? null;
        if (! is_string($description) || trim($description) === '') {
            return 'The front matter has no description.';
        }
        if (trim($matches[2]) === '') {
            return 'SKILL.md has no instructions.';
        }

        return null;
    }

    /**
     * Write the set to `<storage>/<sha>/`: built in a temporary folder, then
     * moved there in one rename.
     *
     * @param  array<string, string>  $skills
     */
    private function install(string $sha, array $skills): void
    {
        $storage = $this->remote->storage();
        File::ensureDirectoryExists($storage, 0755);
        $temporary = $storage.'/.tmp-'.Str::random(12);
        $target = $storage.'/'.$sha;

        try {
            foreach ($skills as $name => $content) {
                File::ensureDirectoryExists($temporary.'/'.$name, 0755);
                if (file_put_contents($temporary.'/'.$name.'/SKILL.md', $content) === false) {
                    throw new SkillsSyncException('The skills could not be written to '.$storage.'.');
                }
            }
            // A folder of this commit left by an earlier run (another source) is replaced.
            if (is_dir($target)) {
                File::deleteDirectory($target);
            }
            if (! @rename($temporary, $target)) {
                throw new SkillsSyncException('The skills could not be written to '.$storage.'.');
            }
        } finally {
            if (is_dir($temporary)) {
                File::deleteDirectory($temporary);
            }
        }
    }

    /**
     * Delete every version but these (and any temporary folder).
     *
     * @param  list<?string>  $keep
     */
    private function prune(array $keep): void
    {
        $storage = $this->remote->storage();
        $names = scandir($storage);
        foreach ($names === false ? [] : $names as $name) {
            if ($name !== '.' && $name !== '..' && ! in_array($name, $keep, true) && is_dir($storage.'/'.$name) && ! is_link($storage.'/'.$name)) {
                File::deleteDirectory($storage.'/'.$name);
            }
        }
    }

    private function github(): PendingRequest
    {
        $request = Http::timeout(20)
            ->connectTimeout(10)
            ->withUserAgent('PanelAlpha-AI-Console')
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28']);
        $token = $this->remote->token();

        return $token === null ? $request : $request->withToken($token);
    }
}
