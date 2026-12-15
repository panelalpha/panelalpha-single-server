<?php

namespace PanelAlpha\AiConsole\Support;

use Laravel\Ai\Approvals\Approval;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Which tool calls wait for the user's Approve (`ai-console.approvals.mode`):
 * `destructive` – a destructive call (the tool's `destructiveHint`) or one
 * whose tool name matches a configured pattern; `always` – every call;
 * `never` – none. The MCP tools (`ConsoleMcpTool`) and the panel tools
 * (`Tools\PanelTool`) both ask here.
 *
 * In `destructive` and `always` mode a call whose tools the user allowed for
 * the conversation ("Allow for this chat", {@see ToolGrants}) runs without
 * asking; a tool matching `ai-console.approvals.never_grant` cannot be
 * allowed that way. A user who turned auto-approve on (their own
 * preference) is never asked: every call runs, deletes and restores too.
 *
 * A call's names are the MCP tool names without laravel/ai's `mcp_tools_`
 * prefix and the console tools' own names; the server's `execute_tools` runs
 * other tools by name, so its call is judged by the names it carries.
 */
final class ConsoleApprovals
{
    public const string DESTRUCTIVE = 'destructive';

    public const string ALWAYS = 'always';

    public const string NEVER = 'never';

    /** The prefix laravel/ai gives MCP tool names. */
    public const string MCP_PREFIX = 'mcp_tools_';

    /** The meta tool that runs other tools (`execute_tools`, its `tools[]` calls run in one request). */
    public const string EXECUTE_TOOLS = 'execute_tools';

    public static function mode(): string
    {
        return Settings::string('approvals.mode', self::DESTRUCTIVE);
    }

    /** Why a call ran without asking ({@see self::judge()}, the Activity tab): the user's auto-approve. */
    public const string RAN_AUTO_APPROVED = 'auto_approved';

    /** ... the tool is allowed for the conversation ("Allow for this chat"). */
    public const string RAN_ALLOWED = 'allowed';

    /** ... the approval policy does not ask for it. */
    public const string RAN_NOT_NEEDED = 'not_needed';

    /**
     * @param  string  $tool  the called tool's own name (shown on the card)
     * @param  bool  $destructive  the tool says it changes or removes something for good
     * @param  list<string>  $names  the tool names the call reaches ({@see self::callNames()})
     * @param  list<string>  $grantNames  the tools the call runs ({@see self::grantNames()})
     * @param  list<string>  $granted  the tools the user allowed for the conversation
     * @param  bool  $autoApprove  the conversation's user turned auto-approve on: nothing asks
     */
    public static function forCall(string $tool, bool $destructive, array $names, array $grantNames = [], array $granted = [], bool $autoApprove = false): Approval|false
    {
        return self::judge($tool, $destructive, $names, $grantNames, $granted, $autoApprove)['approval'];
    }

    /**
     * {@see self::forCall()} with why a call that does not ask runs: the
     * policy does not ask for it (`not_needed`), else the user's auto-approve
     * (`auto_approved`), else the tools allowed for the conversation
     * (`allowed`); `ran` is null for a call that asks.
     *
     * @param  list<string>  $names
     * @param  list<string>  $grantNames
     * @param  list<string>  $granted
     * @return array{approval: Approval|false, ran: self::RAN_*|null}
     */
    public static function judge(string $tool, bool $destructive, array $names, array $grantNames = [], array $granted = [], bool $autoApprove = false): array
    {
        $approval = self::policy($tool, $destructive, $names);

        return match (true) {
            $approval === false => ['approval' => false, 'ran' => self::RAN_NOT_NEEDED],
            $autoApprove => ['approval' => false, 'ran' => self::RAN_AUTO_APPROVED],
            self::grantable($grantNames) && array_diff($grantNames, $granted) === [] => ['approval' => false, 'ran' => self::RAN_ALLOWED],
            default => ['approval' => $approval, 'ran' => null],
        };
    }

    /**
     * What the approval mode asks of a call before the user's own grants.
     *
     * @param  list<string>  $names
     */
    private static function policy(string $tool, bool $destructive, array $names): Approval|false
    {
        $mode = self::mode();
        if ($mode === self::NEVER) {
            return false;
        }
        if ($mode === self::ALWAYS) {
            return Approval::required(__('ai-console::console.approval.always', ['tool' => $tool]));
        }
        if ($destructive) {
            return Approval::required(__('ai-console::console.approval.destructive', ['tool' => $tool]));
        }

        foreach ($names as $name) {
            if (self::matchesDestructivePattern($name)) {
                return Approval::required(__('ai-console::console.approval.destructive', ['tool' => $name]));
            }
        }

        return false;
    }

    /**
     * The tool names a call reaches: the tool's own (without `mcp_tools_`),
     * and for `execute_tools` every name in its arguments.
     *
     * @param  string  $tool  the laravel/ai tool name (`mcp_tools_<name>` or `panel_<name>`)
     * @param  array<array-key, mixed>  $arguments
     * @return list<string>
     */
    public static function callNames(string $tool, array $arguments): array
    {
        $name = str_starts_with($tool, self::MCP_PREFIX) ? substr($tool, strlen(self::MCP_PREFIX)) : $tool;
        $names = [$name];
        if ($name !== self::EXECUTE_TOOLS) {
            return $names;
        }

        array_walk_recursive($arguments, static function (mixed $value, int|string $key) use (&$names): void {
            if (is_string($value) && in_array($key, ['name', 'tool', 'tool_name'], true)) {
                $names[] = $value;
            }
        });

        return $names;
    }

    /**
     * The tools a call runs, the names "Allow for this chat" adds: the tool's
     * own (without `mcp_tools_`), and for `execute_tools` the tools it runs
     * (its `calls[].name`) rather than `execute_tools` itself.
     *
     * @param  string  $tool  the laravel/ai tool name (`mcp_tools_<name>` or `panel_<name>`)
     * @param  array<array-key, mixed>  $arguments
     * @return list<string>
     */
    public static function grantNames(string $tool, array $arguments): array
    {
        $name = str_starts_with($tool, self::MCP_PREFIX) ? substr($tool, strlen(self::MCP_PREFIX)) : $tool;
        if ($name !== self::EXECUTE_TOOLS) {
            return $name === '' ? [] : [$name];
        }

        $names = [];
        foreach (Payload::objects($arguments['calls'] ?? null) as $call) {
            $inner = Payload::nullableString($call['name'] ?? null);
            if ($inner !== null && $inner !== '' && $inner !== self::EXECUTE_TOOLS) {
                $names[] = $inner;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether "Allow for this chat" may be offered for a call: it runs a tool
     * and none of its tools is one that always asks (`never_grant`).
     *
     * @param  list<string>  $grantNames  {@see self::grantNames()}
     */
    public static function grantable(array $grantNames): bool
    {
        if ($grantNames === []) {
            return false;
        }

        foreach ($grantNames as $name) {
            if (self::matchesAny($name, 'approvals.never_grant')) {
                return false;
            }
        }

        return true;
    }

    public static function matchesDestructivePattern(string $name): bool
    {
        return self::matchesAny($name, 'approvals.patterns');
    }

    /** A pattern of the setting matches the name as whole words (`project_delete` matches `delete`). */
    private static function matchesAny(string $name, string $setting): bool
    {
        foreach (Settings::strings($setting) as $pattern) {
            if (preg_match('/(^|_)'.preg_quote($pattern, '/').'(_|$)/i', $name) === 1) {
                return true;
            }
        }

        return false;
    }
}
