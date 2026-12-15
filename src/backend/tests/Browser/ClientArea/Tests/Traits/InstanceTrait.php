<?php

namespace Tests\Browser\ClientArea\Tests\Traits;

/**
 * Fixtures shared by the Instances/Hosting browser tests. The panel has no
 * plan, server or service tables and the suite runs against a shared Engine,
 * so the instance-dependent tests are skipped.
 */
trait InstanceTrait
{
    private function setServer(): object
    {
        return (object) ['id' => 1];
    }

    /**
     * The plan config keys the browser steps read.
     */
    private function setPlan(
        string $whmPackage,
        string $onboarding,
        int $serverId,
        bool $theme = false,
        bool $advanced = false,
    ): object {
        $config = [
            'onboarding' => [
                'method' => $onboarding,
                'standard_ask_for_theme' => $theme,
                'standard_fields' => [
                    'language' => $advanced,
                    'database_name' => $advanced,
                    'database_prefix' => $advanced,
                    'admin_username' => $advanced,
                    'admin_email' => $advanced,
                    'admin_password' => $advanced,
                ],
            ],
            'billing' => ['upgrade_link' => 'https://www.panelalpha.com/'],
        ];

        return new class($config) implements \ArrayAccess
        {
            public int $id = 1;

            /** @param array<string, mixed> $config */
            public function __construct(public array $config) {}

            public function offsetExists(mixed $offset): bool
            {
                return $offset === 'config';
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $offset === 'config' ? $this->config : null;
            }

            public function offsetSet(mixed $offset, mixed $value): void {}

            public function offsetUnset(mixed $offset): void {}
        };
    }

    /**
     * @return array{site_name: string, domain: string}
     */
    private function generateFakeData(): array
    {
        $faker = \Faker\Factory::create();

        return [
            'site_name' => $faker->domainWord(),
            'domain' => $faker->domainWord().'.com',
        ];
    }
}
