<?php

namespace Tests\Feature\ClientArea;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\CopyDomain;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Tests\TestCase;

/**
 * The domain a copy of a project is made under ({@see CopyDomain}).
 *
 * Contract:
 * - a domain the caller names is used as it is, and its refusal is the answer;
 * - else the project's own domain when the server the copy goes to does not
 *   have it (a copy onto another server), and `copied-NNNN-<domain>` when it
 *   does (always on the project's own server);
 * - a name the Engine refuses as taken is followed by another
 *   `copied-NNNN-<domain>`, ten at most; any other refusal ends the copy;
 * - a project without a domain, or on a name the PanelAlpha proxy assigns,
 *   leaves the name to the Engine.
 */
class CopyDomainTest extends TestCase
{
    use RefreshDatabase;

    private const string COPIED = '/^copied-[1-9][0-9]{3}-shop\.example\.com$/';

    public function test_a_domain_the_caller_names_is_used_as_it_is(): void
    {
        $asked = [];
        $made = CopyDomain::attempt($this->project(), ['shop.example.com'], 'new.example.org', static function (?string $domain) use (&$asked): string {
            $asked[] = $domain;

            return 'made';
        });

        $this->assertSame('made', $made);
        $this->assertSame(['new.example.org'], $asked);

        // Its refusal is not worked around.
        $calls = 0;
        try {
            CopyDomain::attempt($this->project('shop2'), ['shop.example.com'], 'new.example.org', static function () use (&$calls): never {
                $calls++;
                throw self::taken();
            });
            $this->fail('The refusal of a named domain must reach the caller.');
        } catch (EngineValidationException) {
            $this->assertSame(1, $calls);
        }
    }

    public function test_on_the_projects_own_server_the_copy_is_named_copied(): void
    {
        $asked = [];
        CopyDomain::attempt($this->project(), ['shop.example.com', 'other.example.com'], null, static function (?string $domain) use (&$asked): bool {
            $asked[] = $domain;

            return true;
        });

        // The server has the project's own domain: it is never asked for.
        $this->assertCount(1, $asked);
        $this->assertMatchesRegularExpression(self::COPIED, (string) $asked[0]);
    }

    /** Stacked prefixes would push the first label past 63 characters. */
    public function test_a_copy_of_a_copy_replaces_its_copied_prefix(): void
    {
        $domain = 'copied-8993-copied-1941-shop.example.com';
        $asked = [];
        CopyDomain::attempt($this->project('shopcopy', $domain), [$domain], null, static function (?string $domain) use (&$asked): bool {
            $asked[] = $domain;

            return true;
        });

        $this->assertCount(1, $asked);
        $this->assertMatchesRegularExpression(self::COPIED, (string) $asked[0]);
    }

    public function test_on_another_server_the_copy_keeps_the_domain_unless_that_server_has_it(): void
    {
        $source = $this->project();

        $asked = [];
        $create = static function (?string $domain) use (&$asked): bool {
            $asked[] = $domain;

            return true;
        };
        CopyDomain::attempt($source, ['other.example.com'], null, $create);
        $this->assertSame(['shop.example.com'], $asked);

        // A project the panel lists on that server has the name (whatever its case).
        $asked = [];
        CopyDomain::attempt($source, ['other.example.com', 'Shop.Example.com'], null, $create);
        $this->assertCount(1, $asked);
        $this->assertMatchesRegularExpression(self::COPIED, (string) $asked[0]);
    }

    public function test_a_name_the_engine_refuses_as_taken_is_followed_by_a_copied_one(): void
    {
        $asked = [];
        $made = CopyDomain::attempt($this->project(), [], null, static function (?string $domain) use (&$asked): string {
            $asked[] = $domain;
            if (count($asked) < 3) {
                throw self::taken();
            }

            return (string) $domain;
        });

        $this->assertCount(3, $asked);
        $this->assertSame('shop.example.com', $asked[0]);
        $this->assertMatchesRegularExpression(self::COPIED, (string) $asked[1]);
        $this->assertMatchesRegularExpression(self::COPIED, (string) $asked[2]);
        $this->assertSame($asked[2], $made);
    }

    public function test_when_no_name_is_free_the_copy_is_refused(): void
    {
        $calls = 0;
        try {
            CopyDomain::attempt($this->project(), [], null, static function () use (&$calls): never {
                $calls++;
                throw self::taken();
            });
            $this->fail('A copy without a free name must be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['domain' => ['A free domain could not be found for the copy. Try again.']], $e->errors());
        }

        // The project's own name, then the ten generated ones.
        $this->assertSame(1 + CopyDomain::ATTEMPTS, $calls);
    }

    public function test_another_refusal_of_the_engine_ends_the_copy(): void
    {
        $calls = 0;
        try {
            CopyDomain::attempt($this->project(), [], null, static function () use (&$calls): never {
                $calls++;
                throw new EngineValidationException('The domain limit is reached.', ['domain' => ['The domain limit is reached.']], [['field' => 'domain', 'code' => 'limit_reached', 'message' => 'The domain limit is reached.']]);
            });
            $this->fail('A refusal that is not about a taken name must reach the caller.');
        } catch (EngineValidationException $e) {
            $this->assertSame('The domain limit is reached.', $e->getMessage());
        }

        $this->assertSame(1, $calls);
    }

    public function test_the_engine_names_the_copy_of_a_project_without_a_domain_or_on_a_proxy_name(): void
    {
        foreach ([null, '', 'quiet-river.panelalpha.online'] as $index => $domain) {
            $asked = [];
            CopyDomain::attempt($this->project('p'.$index, $domain), ['quiet-river.panelalpha.online'], null, static function (?string $domain) use (&$asked): bool {
                $asked[] = $domain;

                return true;
            });

            $this->assertSame([null], $asked);
        }
    }

    private function project(string $username = 'shop', ?string $domain = 'shop.example.com'): Application
    {
        return Application::query()->create(['engine_id' => 1, 'engine_username' => $username, 'domain' => $domain, 'status' => 'active', 'engine_created_at' => now()]);
    }

    private static function taken(): EngineValidationException
    {
        return new EngineValidationException('Domain already exists.', ['domain' => ['Domain already exists.']], [['field' => 'domain', 'code' => 'domain_taken', 'message' => 'Domain already exists.']]);
    }
}
