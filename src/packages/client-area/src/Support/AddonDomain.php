<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * The panel gives every addon domain its `www` alias itself: the Engine adds
 * one to a main domain only, and accepts
 * the alias list in the create body (`POST E:/domains`, openapi-2.3.0).
 */
final class AddonDomain
{
    /**
     * The alias list also loses repeated names (without case): the Engine
     * writes each one into the vhost's `server_name`.
     *
     * @param  array<string, mixed>  $params  the Engine's domain body
     * @return array<string, mixed>
     */
    public static function withWwwAlias(array $params): array
    {
        /** @var mixed $given */
        $given = $params['aliases'] ?? null;
        if (is_array($given)) {
            $params['aliases'] = self::distinct($given);
        }

        $domain = strtolower(trim(Payload::string($params['domain'] ?? null)));

        if (($params['type'] ?? null) !== 'addon' || $domain === '' || str_starts_with($domain, 'www.')) {
            return $params;
        }

        /** @var list<mixed> $aliases */
        $aliases = is_array($params['aliases'] ?? null) ? $params['aliases'] : [];
        $www = 'www.'.$domain;
        if (! in_array($www, array_map(static fn (mixed $alias): mixed => is_string($alias) ? strtolower(trim($alias)) : $alias, $aliases), true)) {
            $aliases[] = $www;
        }
        $params['aliases'] = $aliases;

        return $params;
    }

    /**
     * @param  array<array-key, mixed>  $aliases
     * @return list<mixed>
     */
    private static function distinct(array $aliases): array
    {
        $seen = [];
        $distinct = [];
        foreach ($aliases as $alias) {
            $key = is_string($alias) ? strtolower(trim($alias)) : null;
            if ($key !== null) {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $distinct[] = $alias;
        }

        return $distinct;
    }
}
