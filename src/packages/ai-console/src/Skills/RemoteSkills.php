<?php

namespace PanelAlpha\AiConsole\Skills;

use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The skills PanelAlpha publishes on GitHub (`ai-console.skills.remote`):
 * where they come from, whether the panel takes them, and the set the last
 * sync installed.
 *
 * The switch is the panel setting `ai-console-skills-remote` (Settings > AI
 * Console), else `AI_CONSOLE_SKILLS_REMOTE` (on by default). Each sync writes
 * one version to `<storage>/<commit>/<name>/SKILL.md`; the panel setting
 * `ai-console-skills-remote-state` is the pointer to the current one (with
 * the source it came from, the previous commit, the times and the last
 * error), so switching sets is one write. A set from another repository,
 * branch or folder than the one configured now is not used.
 */
final class RemoteSkills
{
    public const string SETTING = 'ai-console-skills-remote';

    public const string STATE_SETTING = 'ai-console-skills-remote-state';

    public const string REPOSITORY = 'panelalpha/agent-skills';

    public const string REF = 'main';

    public const string PATH = 'panel/skills';

    /** `owner/name` of a GitHub repository. */
    private const string REPOSITORY_PATTERN = '/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/[A-Za-z0-9._-]{1,100}\z/';

    /** A branch, tag or commit: Git's ref characters, no `..`, no leading `-` or `/`. */
    private const string REF_PATTERN = '/\A(?!.*\.\.)(?![-\/])[A-Za-z0-9._\/-]{1,200}\z/';

    /** A folder of the repository: plain segments, no `.` or `..`. */
    private const string PATH_PATTERN = '/\A(?:[A-Za-z0-9_-][A-Za-z0-9._-]{0,99})(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}){0,9}\z/';

    /** A Git object id: SHA-1, or SHA-256 for a repository that uses it. */
    public const string SHA_PATTERN = '/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/';

    public function __construct(private readonly PanelSettings $settings) {}

    public function enabled(): bool
    {
        $stored = $this->settings->get(self::SETTING);

        return $stored === null ? Settings::bool('skills.remote.enabled', true) : $stored === 'true';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->settings->set(self::SETTING, $enabled ? 'true' : 'false');
    }

    public function repository(): string
    {
        return Settings::string('skills.remote.repository', self::REPOSITORY);
    }

    public function ref(): string
    {
        return Settings::string('skills.remote.ref', self::REF);
    }

    public function path(): string
    {
        return trim(Settings::string('skills.remote.path', self::PATH), '/');
    }

    /** The configured source, as the state remembers it. */
    public function source(): string
    {
        return $this->repository().'@'.$this->ref().':'.$this->path();
    }

    /**
     * Why the configured source cannot be read, or null when it can.
     */
    public function invalidSource(): ?string
    {
        return match (true) {
            preg_match(self::REPOSITORY_PATTERN, $this->repository()) !== 1 => 'The skills repository must be a GitHub "owner/name".',
            preg_match(self::REF_PATTERN, $this->ref()) !== 1 => 'The skills branch is not a valid Git ref.',
            preg_match(self::PATH_PATTERN, $this->path()) !== 1 => 'The skills folder must be a plain path inside the repository.',
            default => null,
        };
    }

    /** Where the synced versions live, one folder per commit. */
    public function storage(): string
    {
        return rtrim(Settings::string('skills.remote.storage', storage_path('app/ai-console/skills-remote')), '/');
    }

    /** A GitHub token for a higher API rate limit (or a private fork); none is needed. */
    public function token(): ?string
    {
        return Settings::asString(config('ai-console.skills.remote.token'));
    }

    /**
     * The folder of the current set: null while the switch is off, before the
     * first sync, or when the set came from another source.
     */
    public function directory(): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        $state = $this->state();
        if ($state['sha'] === null || $state['source'] !== $this->source()) {
            return null;
        }
        $directory = $this->storage().'/'.$state['sha'];

        return is_dir($directory) ? $directory : null;
    }

    /**
     * @return array{sha: ?string, previous: ?string, source: ?string, synced_at: ?string, checked_at: ?string, error: ?string, rejected: list<array{name: string, reason: string}>, unpublished: ?string}
     */
    public function state(): array
    {
        $stored = Payload::object(json_decode($this->settings->get(self::STATE_SETTING) ?? '', true));
        $sha = Payload::nullableString($stored['sha'] ?? null);
        $previous = Payload::nullableString($stored['previous'] ?? null);

        $rejected = [];
        foreach (Payload::objects($stored['rejected'] ?? null) as $item) {
            $name = Payload::nullableString($item['name'] ?? null);
            $reason = Payload::nullableString($item['reason'] ?? null);
            if ($name !== null && $reason !== null) {
                $rejected[] = ['name' => $name, 'reason' => $reason];
            }
        }

        return [
            // Only an object id names a folder: a hand-edited state cannot point outside the storage.
            'sha' => $sha !== null && preg_match(self::SHA_PATTERN, $sha) === 1 ? $sha : null,
            'previous' => $previous !== null && preg_match(self::SHA_PATTERN, $previous) === 1 ? $previous : null,
            'source' => Payload::nullableString($stored['source'] ?? null),
            'synced_at' => Payload::nullableString($stored['synced_at'] ?? null),
            'checked_at' => Payload::nullableString($stored['checked_at'] ?? null),
            'error' => Payload::nullableString($stored['error'] ?? null),
            'rejected' => $rejected,
            // `<commit>@<source>` of the last check that found no skills folder there.
            'unpublished' => Payload::nullableString($stored['unpublished'] ?? null),
        ];
    }

    /**
     * Merge these values into the state, in one write.
     *
     * @param  array{sha?: ?string, previous?: ?string, source?: ?string, synced_at?: ?string, checked_at?: ?string, error?: ?string, rejected?: list<array{name: string, reason: string}>, unpublished?: ?string}  $values
     */
    public function record(array $values): void
    {
        $this->settings->set(self::STATE_SETTING, (string) json_encode([...$this->state(), ...$values], JSON_UNESCAPED_SLASHES));
    }

    /**
     * What Settings > AI Console shows of it.
     *
     * @return array{enabled: bool, repository: string, ref: string, path: string, url: string, commit: ?string, commit_url: ?string, active: bool, synced_at: ?string, checked_at: ?string, error: ?string, rejected: list<array{name: string, reason: string}>}
     */
    public function describe(): array
    {
        $state = $this->state();
        $current = $state['source'] === $this->source() ? $state['sha'] : null;
        $repository = $this->repository();

        return [
            'enabled' => $this->enabled(),
            'repository' => $repository,
            'ref' => $this->ref(),
            'path' => $this->path(),
            'url' => 'https://github.com/'.$repository.'/tree/'.$this->ref().'/'.$this->path(),
            'commit' => $current,
            'commit_url' => $current === null ? null : 'https://github.com/'.$repository.'/tree/'.$current.'/'.$this->path(),
            // The set is installed and in use.
            'active' => $this->directory() !== null,
            // When the set in use was installed (a set from another source is not in use).
            'synced_at' => $current === null ? null : $state['synced_at'],
            'checked_at' => $state['checked_at'],
            'error' => $state['error'],
            'rejected' => $state['rejected'],
        ];
    }
}
