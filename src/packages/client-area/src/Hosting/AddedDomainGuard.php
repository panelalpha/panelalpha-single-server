<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PlanDomainGuard;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The checks a name passes before the Hosting Domains page adds it to an
 * existing project, as a new domain or as an alias of one, ahead of the
 * project's Engine. Each Engine knows only its own domains, so the panel-wide
 * availability check ({@see DomainValidation::assertAvailable()}) keeps a
 * project on one server from taking a name a project on another holds.
 */
final class AddedDomainGuard
{
    public function __construct(
        private readonly PlanDomainGuard $plan,
        private readonly DomainValidation $validation,
    ) {}

    /**
     * @param  array<string, mixed>  $params  the new domain's request body
     *
     * @throws ValidationException
     */
    public function assertCreateAllowed(Authenticatable $user, Application $application, array $params): void
    {
        $domain = Payload::string($params['domain'] ?? null);
        $aliases = Payload::strings($params['aliases'] ?? null);

        $this->plan->assertProjectAllows($application, [$domain, ...$aliases]);
        $this->plan->assertProjectZoneFree($application, $domain);
        if (! $this->isOwn($application, $domain)) {
            $this->validation->assertAvailable($user, $domain);
        }
        $this->assertAliasesAvailable($user, $application, $aliases);
    }

    /**
     * @param  array<string, mixed>  $params  the domain update's request body
     *
     * @throws ValidationException keyed `aliases`
     */
    public function assertAliasesAllowed(Authenticatable $user, Application $application, array $params): void
    {
        if (! is_array($params['aliases'] ?? null)) {
            return;
        }

        $aliases = Payload::strings($params['aliases']);
        $this->plan->assertProjectAllows($application, $aliases, 'aliases');
        $this->assertAliasesAvailable($user, $application, $aliases);
    }

    /**
     * A name the project already has, and a wildcard, which is no domain
     * name, are left to the project's Engine.
     *
     * @param  list<string>  $aliases
     *
     * @throws ValidationException keyed `aliases`
     */
    private function assertAliasesAvailable(Authenticatable $user, Application $application, array $aliases): void
    {
        foreach ($aliases as $alias) {
            if ($this->isOwn($application, $alias) || preg_match(DomainValidation::NAME, $alias) !== 1) {
                continue;
            }

            try {
                $this->validation->assertAvailable($user, $alias);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['aliases' => [sprintf(ServerAccountService::ALIAS_NOT_AVAILABLE, $alias)]]);
            }
        }
    }

    private function isOwn(Application $application, string $name): bool
    {
        $own = array_map(self::bareName(...), $application->hostNames());

        return in_array(self::bareName($name), $own, true);
    }

    private static function bareName(string $name): string
    {
        $name = strtolower(trim($name));

        return str_starts_with($name, 'www.') ? substr($name, 4) : $name;
    }
}
