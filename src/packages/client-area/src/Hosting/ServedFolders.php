<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use Throwable;

/**
 * The folders a project's sites are served from: its domains' document roots
 * and every folder above one. Taking one away takes the site down.
 */
final class ServedFolders
{
    /**
     * The first path that is a domain's document root or a folder above one, or null.
     *
     * @param  list<string>  $paths  normalized
     */
    public function holding(Application $application, array $paths): ?string
    {
        if ($paths === []) {
            return null;
        }
        $roots = $this->documentRoots($application);
        foreach ($paths as $path) {
            if (self::holdsDocumentRoot($path, $roots)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $roots
     */
    private static function holdsDocumentRoot(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($root.'/', $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The project's document roots: its domains' roots and its own domain's default one. A lookup that fails leaves
     * the Engine's default layout (`{domain}/public_html`).
     *
     * @return list<string>
     */
    private function documentRoots(Application $application): array
    {
        $roots = [...$this->engineDocumentRoots($application), self::defaultDocumentRoot((string) ($application->domain ?? ''))];

        return array_values(array_filter(array_unique($roots), static fn (string $root): bool => $root !== ''));
    }

    /**
     * @return list<string>
     */
    private function engineDocumentRoots(Application $application): array
    {
        try {
            $domains = (new DomainsApi($application->engine()))->domains($application->engineProject());

            return array_map(self::domainDocumentRoot(...), $domains);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $domain  an Engine domain row
     */
    private static function domainDocumentRoot(array $domain): string
    {
        $root = self::documentRootPath(Payload::string(Payload::object($domain['details'] ?? null)['document_root'] ?? null));

        return $root !== '' ? $root : self::defaultDocumentRoot(Payload::string($domain['domain'] ?? null));
    }

    private static function defaultDocumentRoot(string $domain): string
    {
        return $domain === '' ? '' : $domain.'/public_html';
    }

    /** A document root spelled as {@see HomePath::normalize()} spells an item's path, so the two compare as equal strings. */
    private static function documentRootPath(string $documentRoot): string
    {
        try {
            return HomePath::normalize(ltrim($documentRoot, '/'));
        } catch (ValidationException) {
            return '';
        }
    }
}
