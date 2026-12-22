<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * A tool's arguments held to its input schema before the tool runs
 * ({@see McpTool::answer()}), for every tool whose code is the panel's: an
 * Engine operation ({@see EngineTool}), a task and the panel's own tools. A
 * {@see RouteTool}'s arguments are its Client Area route's to validate, as
 * the browser's are, once its required ones are there and none has the
 * wrong shape ({@see refuseMisshapen()}).
 *
 * The schema keywords the tools use are checked: `type` (one or a list),
 * `enum`, `required`, `minimum`, `maximum`, `minLength`, `maxLength`,
 * `minItems`, `properties`, `additionalProperties` and `items`, nested objects and arrays
 * included. A value that only reads as its type from a REST request comes in
 * as that type: a numeric string as an integer or a number, `true`, `false`,
 * `1` or `0` as a boolean, an integer as a string. A fractional or
 * out-of-range number is not read as a string, since PHP's text of it is not
 * what was sent. An optional argument sent as null where the schema takes no
 * null is left out, as if not sent. An argument the schema does not name is
 * kept for the tool, which passes on only the ones it declares; a tool that
 * changes something refuses one first ({@see refuseUndeclared()}).
 *
 * Every argument that does not fit is named in one 422.
 */
final class ToolArguments
{
    private const array TRUE = ['true', '1', 1];

    private const array FALSE = ['false', '0', 0];

    /**
     * A `tools/call`'s `arguments` as both MCP servers take it (the Client
     * Area's and the Admin Area's): left out, or a JSON object (`{}` decodes
     * to an empty array, and PHP clients send an empty map as `[]`). A string,
     * a number or a list is not arguments.
     */
    public static function isObject(mixed $arguments): bool
    {
        return $arguments === null || (is_array($arguments) && ($arguments === [] || ! array_is_list($arguments)));
    }

    /**
     * @param  array<string, mixed>  $schema  the tool's `inputSchema`
     * @param  array<string, mixed>  $arguments
     * @param  string  $tool  the tool's name, for the refusal
     * @param  bool  $projectName  a top-level `name` is the project's username (a project tool); a server tool's `name` is its own field
     * @return array<string, mixed> the arguments, each read as its type
     *
     * @throws UserApiRefusal
     */
    public static function checked(array $schema, array $arguments, string $tool, bool $projectName = true): array
    {
        $errors = [];
        $checked = self::object($schema, $arguments, '', $errors, $tool, $projectName);
        if ($errors !== []) {
            throw new UserApiRefusal(422, implode(' ', $errors));
        }

        return $checked;
    }

    /**
     * A route tool's arguments before its route reads them: every required
     * one there, and none of the wrong shape, where a list, an object or a
     * boolean is sent for something else or the schema takes a list or an
     * object (nested items included). A scalar for a scalar is the route's
     * to validate, in its own words. 422, every argument in one message.
     *
     * @param  array<string, mixed>  $schema  the tool's `inputSchema`
     * @param  array<string, mixed>  $arguments
     * @param  bool  $projectName  as {@see checked()}
     *
     * @throws UserApiRefusal
     */
    public static function refuseMisshapen(array $schema, array $arguments, string $tool, bool $projectName = true): void
    {
        $properties = Payload::object($schema['properties'] ?? null);
        $shaped = [];
        $sent = [];
        foreach ($arguments as $name => $value) {
            $property = $properties[$name] ?? null;
            if (! is_array($property) || $value === null) {
                continue;
            }
            $property = Payload::object($property);
            if (is_array($value) || is_bool($value) || array_intersect(self::types($property), ['array', 'object']) !== []) {
                $shaped[$name] = $property;
                $sent[$name] = $value;
            }
        }
        $missing = array_values(array_filter(Payload::strings($schema['required'] ?? null), static fn (string $name): bool => ! self::given($schema, $arguments, $name)));

        self::checked(['type' => 'object', 'properties' => $shaped, 'required' => $missing], $sent, $tool, $projectName);
    }

    /**
     * Refuses the arguments the schema's `properties` do not name (422, all
     * of them in one message, with the ones it takes), unless the schema
     * takes any other (`additionalProperties` true or a schema).
     *
     * @param  array<string, mixed>  $schema  the tool's `inputSchema`
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    public static function refuseUndeclared(array $schema, array $arguments, string $tool): void
    {
        /** @var mixed $open */
        $open = $schema['additionalProperties'] ?? false;
        if ($open === true || is_array($open)) {
            return;
        }
        $declared = array_map('strval', array_keys(Payload::object($schema['properties'] ?? null)));
        $undeclared = array_values(array_diff(array_map('strval', array_keys($arguments)), $declared));
        if ($undeclared === []) {
            return;
        }

        throw new UserApiRefusal(422, implode(', ', array_map(static fn (string $name): string => '`'.$name.'`', $undeclared))
            .(count($undeclared) === 1 ? ' is not an argument of ' : ' are not arguments of ').$tool
            .($declared === [] ? '; it takes none.' : '; it takes: '.implode(', ', $declared).'.'));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $value
     * @param  list<string>  $errors
     * @param  bool  $projectName  only a project tool's top-level `name` is the project's username: a server tool's
     *                             (`backup_container_create`) is the new store's own name, and naming a project there
     *                             made a store called after it
     * @return array<string, mixed>
     */
    private static function object(array $schema, array $value, string $at, array &$errors, string $tool, bool $projectName = false): array
    {
        foreach (Payload::strings($schema['required'] ?? null) as $name) {
            if (! self::given($schema, $value, $name)) {
                $errors[] = ($projectName && $at === '' && $name === 'name' ? "Pass the project's username as `name`" : 'Pass `'.self::name($at, $name).'`')
                    .($tool === '' ? '.' : ' to call '.$tool.'.');
            }
        }

        $names = [];
        foreach (array_map('strval', array_keys($value)) as $name) {
            $property = self::propertyOf($schema, $name);
            if ($property === null && ($schema['additionalProperties'] ?? null) === false) {
                $errors[] = '`'.self::name($at, $name).'` is not an argument here.';

                continue;
            }
            if ($property !== null && ($value[$name] ?? null) === null && ! self::takesNull($property)) {
                // Left out, as an optional argument not sent (a required one is named above).
                continue;
            }
            $names[] = $name;
        }

        return array_combine($names, array_map(
            static function (string $name) use ($schema, $value, $at, &$errors, $tool): mixed {
                $property = self::propertyOf($schema, $name);

                return $property === null ? $value[$name] ?? null : self::value($property, $value[$name] ?? null, self::name($at, $name), $errors, $tool);
            },
            $names,
        ));
    }

    /**
     * The schema of one of an object's properties: its own, else the
     * object's `additionalProperties` schema; null for none.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private static function propertyOf(array $schema, string $name): ?array
    {
        $properties = Payload::object($schema['properties'] ?? null);
        if (is_array($properties[$name] ?? null)) {
            return Payload::object($properties[$name]);
        }

        return is_array($schema['additionalProperties'] ?? null) ? Payload::object($schema['additionalProperties']) : null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private static function value(array $schema, mixed $value, string $at, array &$errors, string $tool): mixed
    {
        $types = self::types($schema);
        if ($types !== [] && ! self::fits($types, $value)) {
            $errors[] = '`'.$at.'` must be '.self::describe($types).'.';

            return $value;
        }

        return self::constrained($schema, $types === [] ? $value : self::read($types, $value), $at, $errors, $tool);
    }

    /**
     * The value held to the schema's other keywords, its items and its
     * properties.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private static function constrained(array $schema, mixed $value, string $at, array &$errors, string $tool): mixed
    {
        $enum = isset($schema['enum']) && is_array($schema['enum']) ? array_values($schema['enum']) : null;
        if ($enum !== null && ! in_array($value, $enum, true)) {
            $errors[] = '`'.$at.'` must be one of: '.implode(', ', array_map(static fn (mixed $option): string => is_scalar($option) ? (string) $option : 'null', $enum)).'.';
        }
        if (is_int($value) || is_float($value)) {
            $minimum = self::number($schema['minimum'] ?? null);
            if ($minimum !== null && $value < $minimum) {
                $errors[] = '`'.$at.'` must be at least '.(string) $minimum.'.';
            }
            $maximum = self::number($schema['maximum'] ?? null);
            if ($maximum !== null && $value > $maximum) {
                $errors[] = '`'.$at.'` must be at most '.(string) $maximum.'.';
            }
        }
        if (is_string($value)) {
            $minLength = Payload::int($schema['minLength'] ?? null);
            if ($minLength !== null && mb_strlen($value) < $minLength) {
                $errors[] = '`'.$at.'` must be at least '.$minLength.' characters.';
            }
            $maxLength = Payload::int($schema['maxLength'] ?? null);
            if ($maxLength !== null && mb_strlen($value) > $maxLength) {
                $errors[] = '`'.$at.'` must be at most '.$maxLength.' characters.';
            }
        }
        if (is_array($value) && array_is_list($value)) {
            // An empty list would reach the route as no `items`.
            $minItems = Payload::int($schema['minItems'] ?? null);
            if ($minItems !== null && count($value) < $minItems) {
                $errors[] = '`'.$at.'` must hold at least '.$minItems.($minItems === 1 ? ' item.' : ' items.');
            }
        }
        if (is_array($value) && array_is_list($value) && is_array($schema['items'] ?? null)) {
            $items = Payload::object($schema['items']);

            // A closure, not an arrow function: the errors are taken by reference.
            return array_map(
                static function (int $index) use ($items, $value, $at, &$errors, $tool): mixed {
                    return self::value($items, $value[$index], $at.'['.$index.']', $errors, $tool);
                },
                array_keys($value),
            );
        }
        if (is_array($value) && in_array('object', self::types($schema), true)) {
            return self::object($schema, Payload::object($value), $at, $errors, $tool);
        }

        return $value;
    }

    /**
     * Whether the value is one of the types, or reads as one from a REST
     * request ({@see read()}).
     *
     * @param  list<string>  $types
     */
    private static function fits(array $types, mixed $value): bool
    {
        foreach ($types as $type) {
            if (self::is($type, $value) || self::readsAs($type, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value as the first type it is, else as the first it reads as.
     *
     * @param  list<string>  $types
     */
    private static function read(array $types, mixed $value): mixed
    {
        foreach ($types as $type) {
            if (self::is($type, $value)) {
                return $value;
            }
        }
        foreach ($types as $type) {
            if (! self::readsAs($type, $value)) {
                continue;
            }

            return match ($type) {
                'integer' => Payload::int($value),
                'number' => is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : (float) Payload::string($value),
                'boolean' => in_array($value, self::TRUE, true),
                default => Payload::string($value),
            };
        }

        return $value;
    }

    private static function is(string $type, mixed $value): bool
    {
        return match ($type) {
            'null' => $value === null,
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            default => true,
        };
    }

    /**
     * Whether a value a REST request (a path, a query string) cannot type
     * reads as the type.
     */
    private static function readsAs(string $type, mixed $value): bool
    {
        return match ($type) {
            'integer' => is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1,
            'number' => is_string($value) && is_numeric($value),
            'boolean' => in_array($value, self::TRUE, true) || in_array($value, self::FALSE, true),
            'string' => is_int($value),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function types(array $schema): array
    {
        return Payload::strings(is_array($schema['type'] ?? null) ? $schema['type'] : [$schema['type'] ?? null]);
    }

    /**
     * A required argument is given when it is sent; null counts only where its
     * schema names the null type.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $value
     */
    private static function given(array $schema, array $value, string $name): bool
    {
        if (($value[$name] ?? null) !== null) {
            return true;
        }
        $property = self::propertyOf($schema, $name);

        return array_key_exists($name, $value) && $property !== null && in_array('null', self::types($property), true);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private static function takesNull(array $schema): bool
    {
        $types = self::types($schema);

        return $types === [] || in_array('null', $types, true);
    }

    private static function number(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * @param  list<string>  $types
     */
    private static function describe(array $types): string
    {
        $words = ['string' => 'a string', 'integer' => 'an integer', 'number' => 'a number', 'boolean' => 'true or false', 'array' => 'a list', 'object' => 'an object', 'null' => 'null'];

        return implode(' or ', array_map(static fn (string $type): string => $words[$type] ?? $type, $types));
    }

    private static function name(string $at, string $name): string
    {
        return $at === '' ? $name : $at.'.'.$name;
    }
}
