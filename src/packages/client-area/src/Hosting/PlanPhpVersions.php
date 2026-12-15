<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The PHP versions a project's plan lets its users pick, as in the old panel:
 * the list shows the Engine's versions the plan allows, and a change to any
 * other version is refused with the old `invalid_php_version` text. Without a
 * plan every version is offered and taken.
 */
final class PlanPhpVersions
{
    /** Old `api/custom_validation.invalid_php_version`. */
    public const string INVALID_PHP_VERSION = 'Invalid PHP version';

    public function __construct(private readonly ServiceDirectory $services) {}

    /**
     * The versions the project's plan allows, or null when no plan limits them.
     *
     * @return list<string>|null
     */
    public function allowed(Application $application): ?array
    {
        return $this->services->ofApplication($application)->allowedPhpVersions;
    }

    /**
     * The Engine's versions the plan allows, in the Engine's order.
     *
     * @param  list<string>  $versions  the Engine's versions
     * @return list<string>
     */
    public function filter(Application $application, array $versions): array
    {
        $allowed = $this->allowed($application);
        if ($allowed === null) {
            return $versions;
        }

        // The old list compared with `in_array()` without `strict`.
        return array_values(array_filter($versions, static fn (string $version): bool => in_array($version, $allowed)));
    }

    public function permits(Application $application, string $version): bool
    {
        $allowed = $this->allowed($application);

        return $allowed === null || in_array($version, $allowed);
    }

    /**
     * @throws ValidationException `php_version` => the old text
     */
    public function assertPermitted(Application $application, string $version): void
    {
        if (! $this->permits($application, $version)) {
            throw ValidationException::withMessages(['php_version' => [self::INVALID_PHP_VERSION]]);
        }
    }
}
