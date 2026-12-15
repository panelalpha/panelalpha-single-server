<?php

namespace PanelAlpha\ClientArea\UserApi;

use stdClass;

/**
 * An Engine MCP server's JSON-RPC response to one request of the panel
 * ({@see EngineMcpCalls}): its `result`, or its `error`. Both are kept as the
 * Engine sent them (JSON objects stay objects), so they pass on unchanged.
 */
final readonly class EngineMcpAnswer
{
    public function __construct(
        public ?stdClass $result,
        public ?stdClass $error = null,
    ) {}

    /**
     * The text of each `text` content item of a tool result, in order.
     *
     * @return list<string>
     */
    public function texts(): array
    {
        return self::textsOf($this->result);
    }

    /**
     * Whether the tool result says the tool failed (`isError`).
     */
    public function isError(): bool
    {
        return $this->error !== null || ($this->result !== null && ($this->result->isError ?? false) === true);
    }

    /**
     * The `text` content items of a tool result object.
     *
     * @return list<string>
     */
    public static function textsOf(mixed $result): array
    {
        if (! $result instanceof stdClass) {
            return [];
        }

        $texts = [];
        foreach (self::objects($result->content ?? null) as $item) {
            if (($item->type ?? null) === 'text' && isset($item->text) && is_string($item->text)) {
                $texts[] = $item->text;
            }
        }

        return $texts;
    }

    /**
     * The JSON object a text holds, objects kept as objects; null for
     * anything else.
     */
    public static function decodeObject(string $json): ?stdClass
    {
        return self::objectOrNull(json_decode($json, false));
    }

    /**
     * The JSON-RPC messages of a decoded message or batch.
     *
     * @return list<stdClass>
     */
    public static function messages(mixed $decoded): array
    {
        if (is_array($decoded)) {
            return self::objects($decoded);
        }
        $object = self::objectOrNull($decoded);

        return $object === null ? [] : [$object];
    }

    private static function objectOrNull(mixed $value): ?stdClass
    {
        return $value instanceof stdClass ? $value : null;
    }

    /**
     * The objects of a JSON list; anything else in it is dropped.
     *
     * @return list<stdClass>
     */
    public static function objects(mixed $value): array
    {
        $array = is_array($value) ? $value : [];

        $objects = [];
        foreach (array_keys($array) as $key) {
            if ($array[$key] instanceof stdClass) {
                $objects[] = $array[$key];
            }
        }

        return $objects;
    }
}
