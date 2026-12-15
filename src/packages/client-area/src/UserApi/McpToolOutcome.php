<?php

namespace PanelAlpha\ClientArea\UserApi;

use stdClass;

/**
 * What one `tools/call` through `<panel>/mcp` came to ({@see McpRouter}): the
 * tool result the client gets, and for the activity log whether it failed,
 * its message, the server (0: the panel answered across servers or refused
 * before choosing one) and the project.
 */
final readonly class McpToolOutcome
{
    /**
     * @param  array<string, mixed>|stdClass  $result
     */
    public function __construct(
        public array|stdClass $result,
        public bool $failed,
        public ?string $message,
        public int $engineId,
        public ?string $project,
    ) {}

    /**
     * A result the panel writes: the payload as JSON text, `isError` when it
     * failed.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function json(array $payload, bool $failed, int $engineId, ?string $project): self
    {
        $text = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self(self::text($text, $failed), $failed, $failed ? $text : null, $engineId, $project);
    }

    /**
     * A refusal is the tool failing, not the transport: a tool error with the
     * refusal's message, so the model can read it and act.
     */
    public static function refused(UserApiRefusal $refusal, int $engineId, ?string $project): self
    {
        return new self(self::text($refusal->getMessage(), true), true, $refusal->getMessage(), $engineId, $project);
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private static function text(string $text, bool $failed): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $failed];
    }
}
