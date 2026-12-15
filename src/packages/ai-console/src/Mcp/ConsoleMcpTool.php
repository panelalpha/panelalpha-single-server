<?php

namespace PanelAlpha\AiConsole\Mcp;

use Closure;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\McpTool;
use Laravel\Ai\Tools\Request;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * One of the panel's MCP tools, as laravel/ai wraps it, with the console's
 * approval policy ({@see ConsoleApprovals}).
 *
 * The server's `execute_tools` runs other tools by name, so its calls are
 * judged by the names they carry. A tool the user allowed for the
 * conversation runs without asking, and so does every call of a user who
 * turned auto-approve on ({@see ToolGrants}).
 *
 * An image in a tool's answer (MCP `image` content) is kept for the console to
 * show (`ConsoleFiles`); the model gets the text and a marker naming it, and
 * the image itself in its next step when {@see Vision} allows (`ShowToolImages`).
 */
final class ConsoleMcpTool extends McpTool
{
    /** The meta tool that runs other tools (`execute_tools`, its `tools[]` calls run in one request). */
    public const EXECUTE_TOOLS = ConsoleApprovals::EXECUTE_TOOLS;

    /**
     * @param  (Closure(string, string): ?string)|null  $keepImage  base64, MIME type => the kept file's name
     * @param  ToolGrants|null  $grants  the tools the user allowed for the conversation and their auto-approve
     * @param  InnerTools|null  $innerTools  the annotations of the tools `execute_tools` runs
     */
    public function __construct(
        object $tool,
        private readonly ?Closure $keepImage = null,
        private readonly ?ToolGrants $grants = null,
        private readonly ?InnerTools $innerTools = null,
    )
    {
        parent::__construct($tool);
    }

    public function handle(Request $request): string
    {
        /** @var \Laravel\Mcp\Client\Primitives\Tool $tool */
        $tool = $this->tool;
        $result = $tool->call($request->all());
        $text = $this->convertResult($result);

        $markers = [];
        foreach ($result->content as $item) {
            if ($this->keepImage === null || ($item['type'] ?? null) !== 'image') {
                continue;
            }
            $data = Payload::nullableString($item['data'] ?? null);
            $mime = Payload::nullableString($item['mimeType'] ?? null);
            if ($data !== null && $mime !== null) {
                $name = ($this->keepImage)($data, $mime);
                if ($name !== null) {
                    $markers[] = sprintf(ConsoleFiles::MARKER, $name);
                }
            }
        }

        if ($markers === []) {
            return $text;
        }

        return trim($text."\n\n".implode("\n", $markers)."\n".app(Vision::class)->imagesLine());
    }

    public function toolName(): string
    {
        /** @var \Laravel\Mcp\Client\Primitives\Tool $tool */
        $tool = $this->tool;

        return $tool->name;
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $annotations = $this->annotations();
        $destructive = ($annotations['destructiveHint'] ?? false) === true;
        $shown = $this->toolName();
        if ($this->toolName() === self::EXECUTE_TOOLS) {
            // Judged by the tools it runs: their own annotations, read from the server;
            // one the console cannot confirm counts as destructive.
            $inner = ConsoleApprovals::grantNames($this->name(), $request->all());
            $destructive = $destructive || $inner === [];
            foreach ($inner as $name) {
                $destructive = $destructive || $this->innerTools === null || $this->innerTools->destructive($name);
            }
            // The card names the tools it runs, not the runner.
            $shown = $inner === [] ? $shown : implode(', ', $inner);
        }

        $verdict = ConsoleApprovals::judge(
            $shown,
            $destructive,
            ConsoleApprovals::callNames($this->name(), $request->all()),
            ConsoleApprovals::grantNames($this->name(), $request->all()),
            $this->grants?->names() ?? [],
            $this->grants?->autoApprove() ?? false,
        );
        $this->grants?->record($request->toolCallId(), $verdict['ran']);

        return $verdict['approval'];
    }

    public static function matchesDestructivePattern(string $name): bool
    {
        return ConsoleApprovals::matchesDestructivePattern($name);
    }
}
