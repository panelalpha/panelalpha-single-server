<?php

namespace PanelAlpha\ClientArea\Provisioning;

/**
 * A project template kept in the template store: standalone data in a backup
 * store every Engine is attached to, under a name. A project on any Engine can
 * be made from it (the Engine's `template` source: a new project, or a fill of
 * an empty one). The store is a different Engine container on every Engine, so
 * the source names the container id of the Engine it is sent to.
 */
final readonly class TemplateSource
{
    /**
     * @param  array<int, int>  $containers  the store's Engine container id, by Engine id
     * @param  string  $name  the template's name in the store
     * @param  string  $type  the new project's row type (`wordpress`, `custom`…)
     * @param  bool  $wordpress  a WordPress site: the Engine needs its administrator
     * @param  bool  $container  a container project (else PHP hosting)
     */
    public function __construct(
        public array $containers,
        public string $name,
        public string $type,
        public bool $wordpress,
        public bool $container,
    ) {}

    /** Whether the store is on that Engine. */
    public function isOn(int $engineId): bool
    {
        return isset($this->containers[$engineId]);
    }

    /**
     * The Engine's `source` object on one Engine, with the WordPress
     * administrator of a WordPress template (the Engine refuses one on any
     * other template); null when the store is not on that Engine.
     *
     * @param  array{admin_user: string, admin_email: string, admin_password: string}|null  $admin
     * @return array{type: string, container: int, name: string, wordpress?: array<string, string>}|null
     */
    public function sourceOn(int $engineId, ?array $admin = null): ?array
    {
        if (! $this->isOn($engineId)) {
            return null;
        }

        $source = ['type' => 'template', 'container' => $this->containers[$engineId], 'name' => $this->name];
        if ($this->wordpress && $admin !== null) {
            $source['wordpress'] = $admin;
        }

        return $source;
    }
}
