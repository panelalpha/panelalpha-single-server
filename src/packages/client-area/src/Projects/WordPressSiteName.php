<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\VisibleName;
use PanelAlpha\EngineClient\Api\WordPressApi;
use Throwable;

/**
 * Keeps the panel's name of a WordPress project on the site's title
 * (`blogname`) when a restore or a push replaces the site's database, and the
 * title with it.
 *
 * Only a name that was the title follows it. A name of its own, such as a
 * staging copy's "(staging) Shop", is the project's label and stays.
 */
final class WordPressSiteName
{
    /** The `applications.name` column. */
    private const int MAX_LENGTH = 255;

    /**
     * Whether the project's name is the site's title, asked before the database is replaced.
     */
    public function named(Application $application): bool
    {
        $name = trim((string) $application->name);
        if ($application->type !== Application::TYPE_WORDPRESS || $name === '') {
            return false;
        }

        return $name === $application->site_name || $name === $this->title($application);
    }

    /**
     * After the database was replaced: the panel's copy of the old title goes,
     * and a project named after the title takes the new one.
     */
    public function replaced(Application $application, bool $named): void
    {
        $title = $named ? $this->title($application) : null;
        $application->forceFill(['site_name' => null] + ($title === null ? [] : ['name' => $title]))->save();
    }

    /** Null when the title cannot be read or shows nothing. */
    private function title(Application $application): ?string
    {
        try {
            $answer = Payload::arrayOrString((new WordPressApi($application->engine(), $application->wordpressInstallPath()))
                ->option($application->engineProject(), 'blogname'));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $stored = Payload::nullableString(is_array($answer) ? ($answer['value'] ?? null) : $answer);
        $title = mb_substr(trim(self::readable((string) $stored)), 0, self::MAX_LENGTH);

        return VisibleName::accepts($title) ? $title : null;
    }

    /** WordPress keeps the title HTML-escaped. */
    public static function readable(string $title): string
    {
        return html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
