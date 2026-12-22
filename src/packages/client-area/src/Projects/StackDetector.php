<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ContainersApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * The runtime stack of a project: WordPress for a
 * WordPress project, else read from the project's containers
 * (`GET /projects/{u}/containers`, {@see ContainersApi::list()}) – the first
 * application image, skipping databases and caches, labelled by a known recipe
 * repository or the image name, with its tag. One rule names the stack for
 * every caller: the Engine's own recipe label (`details.deploy_label`) first,
 * then a known recipe repository, then the image name, each shown through
 * {@see ProjectStack::displayName()}. The answer also carries `runtime`: the
 * Engine's `details.deploy_runtime`, else the image name in lower case, so a
 * screen can pick an icon for a recipe it has no logo for. A classic project
 * has no containers and a failed read falls back to the repository/source
 * label.
 *
 * Computed when asked (the mirror has no column for it): the Admin Area's
 * detected-stack refresh and the Source card's queued refresh
 * ({@see ProjectSourceDetails}).
 */
final class StackDetector
{
    /** @var list<string> */
    private const INTERNAL_SERVICE_NAMES = [
        'db', 'database', 'postgres', 'postgresql', 'mysql', 'mariadb', 'redis', 'cache', 'mongo', 'mongodb',
        'rabbitmq', 'amqp', 'memcached', 'elastic', 'elasticsearch', 'cassandra', 'influx', 'influxdb',
    ];

    /** @var list<string> */
    private const INTERNAL_SERVICE_IMAGE_REGEXES = [
        '/^postgres(:|$|-)/i',
        '/^postgresql(:|$|-)/i',
        '/^mysql(:|$|-)/i',
        '/^mariadb(:|$|-)/i',
        '/^redis(:|$|-)/i',
        '/^mongo(db)?(:|$|-)/i',
        '/^rabbitmq(:|$|-)/i',
        '/^memcached(:|$|-)/i',
        '/^elasticsearch(:|$|-)/i',
        '/^cassandra(:|$|-)/i',
        '/^influxdb(:|$|-)/i',
    ];

    /**
     * @return array<string, mixed>
     */
    public function detect(Application $application): array
    {
        if ($application->type === Application::TYPE_WORDPRESS) {
            return ['label' => 'WordPress', 'name' => 'WordPress', 'kind' => 'wordpress', 'source' => 'wordpress', 'version' => null, 'primary_image' => null, 'services' => [], 'runtime' => null];
        }

        return $this->named($application, $this->read($application));
    }

    /**
     * The stack as the containers (or the fallback) give it, before the
     * Engine's recipe label and the runtime are applied.
     *
     * @return array<string, mixed>
     */
    private function read(Application $application): array
    {
        if (! $application->isContainer()) {
            return $this->fallback($application);
        }

        try {
            $containers = (new ContainersApi($application->engine()))->list($application->engineProject());
        } catch (EngineException $e) {
            report($e);

            return $this->fallback($application);
        }

        return $this->fromContainers($application, $containers);
    }

    /**
     * Apply the Engine's recipe label and add the runtime. The label wins over
     * the image name (`project-app` for a Dockerfile build); it is shown alone,
     * without the image tag.
     *
     * @param  array<string, mixed>  $stack
     * @return array<string, mixed>
     */
    private function named(Application $application, array $stack): array
    {
        $details = Payload::object(Payload::object($application->engine_payload ?? [])['details'] ?? []);

        $recipe = Payload::nullableString($details['deploy_label'] ?? null);
        if ($recipe !== null && $recipe !== '') {
            $name = ProjectStack::displayName($recipe);
            $stack['name'] = $name;
            $stack['label'] = $name;
            // The tag is the base image's (`node:22` under Express): not the recipe's version.
            if (strcasecmp($name, (string) self::displayImageName(Payload::nullableString($stack['primary_image'] ?? null))) !== 0) {
                $stack['version'] = null;
            }
        }

        $runtime = Payload::nullableString($details['deploy_runtime'] ?? null);
        if ($runtime === null || $runtime === '') {
            $image = Payload::nullableString($stack['primary_image'] ?? null);
            $runtime = self::imageBasename($image);
            $runtime = $runtime !== null ? strtolower($runtime) : null;
        }
        $stack['runtime'] = $runtime;

        return $stack;
    }

    /**
     * The project's source context: `type`, `source_type`, `repo_name`.
     *
     * @return array{type: string, source_type: string|null, repo_name: string|null}
     */
    public static function context(Application $application): array
    {
        $type = $application->type === Application::TYPE_WORDPRESS ? Application::TYPE_WORDPRESS : Application::TYPE_CUSTOM;
        if ($type === Application::TYPE_WORDPRESS) {
            return ['type' => $type, 'source_type' => null, 'repo_name' => null];
        }

        $repo = $application->gitRepositoryUrl();

        return [
            'type' => $type,
            'source_type' => $repo !== null || $application->waitsForRepository() ? 'git' : ($application->isContainer() ? 'files' : null),
            'repo_name' => ProjectStack::parseRepoName($repo),
        ];
    }

    /**
     * @param  list<array{name: string, service: string, status: string, status_text: string, health: string|null, image: string, created_at: string|null, exit_code: int, ports?: list<array{target_port: int, published_port: int, protocol: string, host_ip: string|null}>}>  $containers
     * @return array<string, mixed>
     */
    private function fromContainers(Application $application, array $containers): array
    {
        $services = [];
        foreach ($containers as $row) {
            // The compose service; the container name (`project-service-1`) without one.
            $name = $row['service'] !== '' ? $row['service'] : $row['name'];
            $image = $row['image'] !== '' ? $row['image'] : null;
            if ($name === '' && $image === null) {
                continue;
            }

            $services[] = [
                'name' => $name !== '' ? $name : (self::imageBasename($image) ?? 'service'),
                'image' => $image,
                'state' => $row['status'] !== '' ? $row['status'] : null,
            ];
        }

        if ($services === []) {
            return $this->fallback($application);
        }

        $primaryImage = $this->primaryImage($services);
        $version = self::tagVersion(self::imageTag($primaryImage));

        $context = self::context($application);
        $base = ProjectStack::KNOWN_REPO_LABELS[strtolower((string) $context['repo_name'])] ?? self::displayImageName($primaryImage)
            ?? ProjectStack::label($context['type'], null, $context['source_type'], $context['repo_name'], null);

        return [
            'label' => self::withVersion($base, $version),
            'name' => $base,
            'kind' => 'custom',
            'source' => 'containers',
            'version' => $version,
            'primary_image' => $primaryImage,
            'services' => $services,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fallback(Application $application): array
    {
        $context = self::context($application);
        $label = ProjectStack::label($context['type'], null, $context['source_type'], $context['repo_name'], null);

        return [
            'label' => $label,
            'name' => $label,
            'kind' => 'custom',
            'source' => 'repo_infer',
            'version' => null,
            'primary_image' => null,
            'services' => [],
        ];
    }

    /**
     * @param  list<array{name: string, image: string|null, state: string|null}>  $services
     */
    private function primaryImage(array $services): ?string
    {
        foreach ($services as $service) {
            if ($service['image'] !== null && $service['image'] !== '' && ! $this->isInternal($service['name'], $service['image'])) {
                return $service['image'];
            }
        }
        foreach ($services as $service) {
            if ($service['image'] !== null && $service['image'] !== '') {
                return $service['image'];
            }
        }

        return null;
    }

    private function isInternal(string $name, ?string $image): bool
    {
        if (in_array(strtolower(trim($name)), self::INTERNAL_SERVICE_NAMES, true)) {
            return true;
        }

        $basename = self::imageBasename($image);
        if ($basename === null) {
            return false;
        }
        foreach (self::INTERNAL_SERVICE_IMAGE_REGEXES as $regex) {
            if (preg_match($regex, $basename) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function displayImageName(?string $image): ?string
    {
        $basename = self::imageBasename($image);

        return $basename !== null ? ProjectStack::displayName($basename) : null;
    }

    private static function withVersion(string $base, ?string $version): string
    {
        if ($version === null || $version === '' || $base === $version || str_ends_with($base, ' '.$version)) {
            return $base;
        }

        return $base.' '.$version;
    }

    /**
     * The image name without registry path, tag or digest
     * (`docker.n8n.io/n8nio/n8n:1.x` → `n8n`).
     */
    public static function imageBasename(?string $image): ?string
    {
        if ($image === null || $image === '') {
            return null;
        }

        $name = self::imageName($image);
        $colon = strrpos($name, ':');
        if ($colon !== false) {
            $name = substr($name, 0, $colon);
        }

        return $name !== '' ? $name : null;
    }

    /**
     * The image tag, or null when missing or `latest`.
     */
    public static function imageTag(?string $image): ?string
    {
        if ($image === null || $image === '') {
            return null;
        }

        $name = self::imageName($image);
        $colon = strrpos($name, ':');
        if ($colon === false) {
            return null;
        }

        $tag = substr($name, $colon + 1);

        return $tag === '' || strcasecmp($tag, 'latest') === 0 ? null : $tag;
    }

    /**
     * The version a tag names (`1.27-alpine` → `1.27`, `v2.4.1` → `2.4.1`),
     * or null for a tag that names none (`alpine`, `bookworm-slim`, `stable`).
     */
    public static function tagVersion(?string $tag): ?string
    {
        if ($tag === null || preg_match('/^v?(\d+(?:\.\d+)*)(?:[-_+].*)?$/i', $tag, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * The last path segment of an image reference, digest dropped.
     */
    private static function imageName(string $image): string
    {
        $withoutDigest = explode('@', $image, 2)[0];
        $slash = strrpos($withoutDigest, '/');

        return $slash === false ? $withoutDigest : substr($withoutDigest, $slash + 1);
    }
}
