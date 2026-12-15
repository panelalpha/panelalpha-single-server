<?php

namespace PanelAlpha\ApiKeys\Gate;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * The {@see KeyPolicy} of each owner model, registered by the application
 * (a singleton): the owner's own model's, else the first registered model it
 * extends. A key of an owner with no policy authenticates nothing.
 */
final class KeyPolicies
{
    /** @var array<class-string<Model>, class-string<KeyPolicy>> */
    private array $policies = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<Model>  $owner
     * @param  class-string<KeyPolicy>  $policy
     */
    public function register(string $owner, string $policy): void
    {
        $this->policies[$owner] = $policy;
    }

    public function for(?Model $owner): ?KeyPolicy
    {
        if ($owner === null) {
            return null;
        }
        // The owner's own model first, then the nearest one it extends.
        $policy = $this->policies[$owner::class] ?? null;
        foreach ($policy === null ? $this->policies : [] as $model => $registered) {
            if ($owner instanceof $model) {
                $policy = $registered;

                break;
            }
        }
        $instance = $policy === null ? null : $this->container->make($policy);

        return $instance instanceof KeyPolicy ? $instance : null;
    }
}
