<?php

namespace PanelAlpha\ApiKeys\Gate;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKey;

/**
 * One call made with a key, as the gate saw it: the key, its owner, what the
 * key may do, the operation the route is ({@see \PanelAlpha\ApiKeys\Operation})
 * and the project it names (null when it names none, or the application has
 * no projects; {@see KeyPolicy::FOREIGN_PROJECT} for one the owner does not
 * have).
 */
final readonly class KeyCall
{
    public function __construct(
        public ApiKey $key,
        public Model $owner,
        public Abilities $abilities,
        public string $operation,
        public ?string $project,
    ) {}
}
