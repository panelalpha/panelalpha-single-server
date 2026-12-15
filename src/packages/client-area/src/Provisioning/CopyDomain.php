<?php

namespace PanelAlpha\ClientArea\Provisioning;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The domain a copy of a project is made under when the caller names none:
 *
 * - the project's own domain, when the server the copy goes to does not have
 *   it yet (a copy onto another server), so the copy is the same site there;
 * - else `copied-NNNN-<domain>`, four random digits, tried up to
 *   {@see self::ATTEMPTS} times until a name is free on that server; a copy
 *   of a copy replaces the `copied-NNNN-` its domain starts with.
 *
 * "Free" is asked twice: the domains the caller knows on that server first
 * (the panel's mirror of it: no Engine call for a name the panel already
 * knows there, the copied project's own on its own server above all), then
 * the Engine itself, whose `domain_taken` refusal also covers the names the
 * mirror does not hold (additional domains and aliases, projects the panel
 * does not list).
 *
 * A name the PanelAlpha proxy assigns (below `panelalpha.online`) cannot be
 * derived by the panel: for a project on one the Engine names the copy, as
 * it does for a project without a domain.
 */
final class CopyDomain
{
    /** How many `copied-NNNN-` names are tried before the copy is refused. */
    public const int ATTEMPTS = 10;

    public const string PREFIX = 'copied-';

    /**
     * Make the copy under the first free name.
     *
     * @template T
     *
     * @param  list<string>  $known  the domains the panel knows on the server the copy goes to
     * @param  string|null  $requested  the domain the caller chose; it is used as it is
     * @param  callable(string|null): T  $create  makes the copy on that server under the domain (null: the Engine names it)
     * @return T
     *
     * @throws ValidationException no free name was found
     * @throws EngineValidationException any other refusal of the Engine
     */
    public static function attempt(Application $source, array $known, ?string $requested, callable $create): mixed
    {
        if ($requested !== null && $requested !== '') {
            return $create($requested);
        }

        $own = strtolower(trim((string) $source->domain));
        if ($own === '' || SystemApi::inOnlineZone($own)) {
            return $create(null);
        }

        $known = array_fill_keys(array_map(strtolower(...), $known), true);
        // A copy of a copy replaces its `copied-NNNN-`, never adds one, so the
        // first label stays within the 63 characters a label may have.
        $base = (string) preg_replace('/^(?:'.preg_quote(self::PREFIX, '/').'\d{4}-)+(?=[^.]+\.)/', '', $own);
        $candidate = $own;
        for ($left = self::ATTEMPTS; ; $left--) {
            if (! isset($known[$candidate])) {
                try {
                    return $create($candidate);
                } catch (EngineValidationException $e) {
                    if (! self::taken($e)) {
                        throw $e;
                    }
                }
            }
            if ($left === 0) {
                break;
            }
            $candidate = self::PREFIX.random_int(1000, 9999).'-'.$base;
        }

        throw ValidationException::withMessages(['domain' => [Payload::string(__('client-area::general.copy_no_free_domain'))]]);
    }

    /** Whether the Engine refused the name because a project of it already has it (its `domain_taken` problem). */
    public static function taken(EngineValidationException $e): bool
    {
        foreach ($e->problems as $problem) {
            if (($problem['code'] ?? null) === 'domain_taken') {
                return true;
            }
        }

        return false;
    }
}
