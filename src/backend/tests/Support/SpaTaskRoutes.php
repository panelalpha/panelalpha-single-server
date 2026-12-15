<?php

namespace Tests\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The addresses the Client Area's Tasks page reads (`tasks.api.ts`), checked
 * against the routes the booted edition registers. The SPA is the same on
 * every edition, so each edition's suite runs this: the paid images have no
 * Community package.
 */
trait SpaTaskRoutes
{
    /** The Tasks page's API file in the Client Area checkout, null when the checkout has no frontend. */
    protected static function tasksApiFile(): ?string
    {
        $file = dirname(base_path()).'/frontend/client-area/src/views/account/tasks/tasks.api.ts';

        return is_file($file) ? $file : null;
    }

    /**
     * Every `api.get(...)` address of the file, its `${...}` parts filled with
     * a row id of one Engine and of several (`"<engine>:<task>"`, encoded as
     * the SPA's `encodeURIComponent` sends it).
     *
     * @return list<string>
     */
    protected static function spaTaskAddresses(string $file): array
    {
        preg_match_all('/api\.get(?:<[^>(]*>)?\(\s*([\'"`])(.+?)\1/s', (string) file_get_contents($file), $matches);

        $addresses = [];
        foreach ($matches[2] as $address) {
            foreach (['12', rawurlencode('1:12')] as $id) {
                $addresses[] = (string) preg_replace('/\$\{[^}]*\}/', $id, $address);
            }
        }

        return array_values(array_unique($addresses));
    }

    protected function assertTheSpaTaskAddressesAreRouted(): void
    {
        $file = self::tasksApiFile();
        if ($file === null) {
            $this->markTestSkipped('No Client Area checkout next to the backend.');
        }

        $addresses = self::spaTaskAddresses($file);
        $this->assertContains('/community/tasks/12/logs', $addresses, 'The Tasks page no longer reads the log address this test knows.');

        $missing = [];
        foreach ($addresses as $address) {
            try {
                app('router')->getRoutes()->match(Request::create('/api'.$address, 'GET'));
            } catch (NotFoundHttpException) {
                $missing[] = 'GET /api'.$address;
            }
        }

        $this->assertSame([], $missing, 'The Tasks page reads addresses this edition does not route.');
    }
}
