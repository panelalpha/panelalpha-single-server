<?php

namespace Tests\Feature;

use App\Support\OversizedRouteIds;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * An id too large for an integer in a numeric route parameter is a 404, never
 * a `TypeError` in a controller typed `int $id`.
 * The Admin Area routes themselves are checked in the paid suite
 * (admin-area-controller `OversizedRouteIdTest`).
 */
final class OversizedRouteIdTest extends TestCase
{
    public function test_the_listener_is_registered(): void
    {
        $this->assertTrue(Event::hasListeners(RouteMatched::class));
        $listeners = array_map(static fn (mixed $listener): string => is_array($listener) ? implode('@', $listener) : (is_string($listener) ? $listener : ''), Event::getRawListeners()[RouteMatched::class] ?? []);
        $this->assertContains(OversizedRouteIds::class.'@handle', $listeners);
    }

    public function test_an_id_too_large_for_an_integer_is_not_found(): void
    {
        foreach (['/items/1/999999999999999999999', '/items/99999999999999999999/1', '/items/1/9223372036854775808'] as $path) {
            $this->assertNotFoundOn($this->numericRoute(), $path);
        }
        // A hand-written `\d+` is a numeric parameter too.
        $this->assertNotFoundOn((new Route(['GET'], '/things/{id}', static fn () => null))->where('id', '\d+'), '/things/18446744073709551616');
    }

    public function test_every_id_an_integer_holds_and_any_other_parameter_pass(): void
    {
        foreach (['/items/1/9223372036854775807', '/items/007/0009223372036854775807', '/items/0/1'] as $path) {
            $this->assertPasses($this->numericRoute(), $path);
        }
        // Not numeric, or numeric by another pattern (an 18-digit cap of its own): left to the route.
        $this->assertPasses(new Route(['GET'], '/free/{name}', static fn () => null), '/free/999999999999999999999');
        $this->assertPasses((new Route(['GET'], '/capped/{id}', static fn () => null))->where('id', '[0-9]{1,18}'), '/capped/1');
    }

    public function test_the_integer_bound(): void
    {
        $this->assertTrue(OversizedRouteIds::fitsAnInteger('0'));
        $this->assertTrue(OversizedRouteIds::fitsAnInteger((string) PHP_INT_MAX));
        $this->assertTrue(OversizedRouteIds::fitsAnInteger('0000000000000000000000001'));
        $this->assertFalse(OversizedRouteIds::fitsAnInteger('9223372036854775808'));
        $this->assertFalse(OversizedRouteIds::fitsAnInteger('10000000000000000000'));
    }

    private function numericRoute(): Route
    {
        return (new Route(['PUT'], '/items/{userId}/{id}', static fn () => null))->whereNumber(['userId', 'id']);
    }

    private function matched(Route $route, string $path): RouteMatched
    {
        $request = Request::create($path, $route->methods()[0]);
        $this->assertTrue($route->matches($request), $path);
        $route->bind($request);

        return new RouteMatched($route, $request);
    }

    private function assertNotFoundOn(Route $route, string $path): void
    {
        try {
            OversizedRouteIds::handle($this->matched($route, $path));
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("{$path} reached the route");
    }

    private function assertPasses(Route $route, string $path): void
    {
        OversizedRouteIds::handle($this->matched($route, $path));
        $this->addToAssertionCount(1);
    }
}
