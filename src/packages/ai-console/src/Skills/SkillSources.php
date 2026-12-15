<?php

namespace PanelAlpha\AiConsole\Skills;

use Illuminate\Support\Str;
use Laravel\Ai\Skills\Skill;
use PanelAlpha\AiConsole\Support\Settings;
use Throwable;

/**
 * The console's skill directories, in the order they override each other:
 * the bundled ones (`resources/skills`, the offline fallback) < the ones
 * synced from PanelAlpha's GitHub repository ({@see RemoteSkills}) < the
 * operator's own (`ai-console.skills.paths`: `storage/app/ai-console/skills`,
 * then `AI_CONSOLE_SKILLS_PATH`). A later directory's skill replaces an
 * earlier one of the same name.
 */
final class SkillSources
{
    public const string BUILT_IN = 'built-in';

    public const string PANELALPHA = 'panelalpha';

    public const string CUSTOM = 'custom';

    public function __construct(private readonly RemoteSkills $remote) {}

    /** The package's own skills. */
    public static function bundled(): string
    {
        return Settings::string('skills.bundled', dirname(__DIR__, 2).'/resources/skills');
    }

    /**
     * The directories that exist, lowest precedence first.
     *
     * @return list<array{path: string, source: string}>
     */
    public function directories(): array
    {
        $bundled = self::bundled();
        $directories = [['path' => $bundled, 'source' => self::BUILT_IN]];

        $remote = $this->remote->directory();
        if ($remote !== null) {
            $directories[] = ['path' => $remote, 'source' => self::PANELALPHA];
        }

        foreach (Settings::strings('skills.paths') as $path) {
            // A config published before `skills.bundled` still lists the bundled directory first.
            if (realpath($path) !== false && realpath($path) === realpath($bundled)) {
                continue;
            }
            $directories[] = ['path' => $path, 'source' => self::CUSTOM];
        }

        return array_values(array_filter($directories, static fn (array $directory): bool => is_dir($directory['path'])));
    }

    /**
     * For laravel/ai's `LoadSkill`, which keeps the first skill of a name:
     * the highest precedence first.
     *
     * @return list<string>
     */
    public function forAgent(): array
    {
        return array_reverse(array_column($this->directories(), 'path'));
    }

    /**
     * The skills the agent gets, by name, with where each one comes from.
     *
     * @return list<array{name: string, description: string, source: string}>
     */
    public function list(): array
    {
        $skills = [];
        foreach ($this->directories() as $directory) {
            $files = glob(rtrim($directory['path'], '/').'/*/SKILL.md');
            foreach ($files === false ? [] : $files as $file) {
                try {
                    $skill = Skill::fromDirectory(dirname($file));
                } catch (Throwable) {
                    // Front matter that is not YAML: laravel/ai would refuse it too.
                    continue;
                }
                if ($skill !== null) {
                    $skills[$skill->name] = [
                        'name' => $skill->name,
                        'description' => Str::squish((string) $skill->description),
                        'source' => $directory['source'],
                    ];
                }
            }
        }
        ksort($skills);

        return array_values($skills);
    }
}
