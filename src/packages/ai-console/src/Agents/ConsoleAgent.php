<?php

namespace PanelAlpha\AiConsole\Agents;

use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasSkills;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Middleware\Stop;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Promptable;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use PanelAlpha\AiConsole\Broadcasting\ConsoleEvents;
use PanelAlpha\AiConsole\Compaction\CompactContext;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Mcp\ConsoleMcpTool;
use PanelAlpha\AiConsole\Mcp\ConsoleTokens;
use PanelAlpha\AiConsole\Mcp\PanelMcp;
use PanelAlpha\AiConsole\Mcp\TaskWaitTool;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsolePreference;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Runs\PendingUserAction;
use PanelAlpha\AiConsole\Runs\StopSignal;
use PanelAlpha\AiConsole\Skills\SkillSources;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Tools\AskUser;
use PanelAlpha\AiConsole\Tools\PanelTool;
use PanelAlpha\AiConsole\Tools\PanelTools;
use PanelAlpha\AiConsole\Vision\ShowToolImages;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserActionGate;

/**
 * The agent of one console conversation. It works in the panel as the user:
 * its tools are the panel's MCP tools the user's own Connect AI assistant gets
 * (the user's projects, with their privileges, `PanelMcp`), the console's own
 * panel tools (creating projects, the site preview, `Tools\PanelTools`), plus
 * the console's skills.
 *
 * `#[RepairToolCalls]`: a call to a tool the panel does not offer goes back to
 * the model as an error instead of ending the turn.
 *
 * It is queued with only its conversation (`SerializesModels`): the MCP
 * client, and with it the user's MCP key, is built in the worker when the
 * run first asks for the tools, never written to the queue.
 *
 * What it sends is the console's: the turns after the last compaction as
 * messages, and the summary of the turns before it in the instructions.
 */
#[RepairToolCalls]
final class ConsoleAgent implements Agent, Conversational, HasMiddleware, HasSkills, HasTools
{
    use Promptable, RemembersConversations;

    /** @var list<ConsoleMcpTool|TaskWaitTool>|null */
    private ?array $mcpTools = null;

    /** @var list<PanelTool>|null */
    private ?array $panelTools = null;

    private ?string $mcpInstructions = null;

    /**
     * The turn this run is: the invocation id of laravel/ai's `BroadcastAgent`
     * job, set before it is queued. A run that is no longer its
     * conversation's current turn stops before its first model call.
     */
    public ?string $turn = null;

    public function __construct(public ConsoleConversation $state) {}

    /** Whether this run is still its conversation's current turn. */
    public function isCurrentTurn(): bool
    {
        return $this->turn === null || $this->state->invocation_id === $this->turn;
    }

    /** The console's own laravel/ai provider, written into `ai.providers` where the run happens. */
    public function provider(): string
    {
        $provider = app(ConsoleProvider::class);
        $provider->apply();

        return $provider->name();
    }

    public function model(): ?string
    {
        return app(ConsoleProvider::class)->model();
    }

    public function maxSteps(): int
    {
        return app(ConsoleProvider::class)->maxSteps();
    }

    /** The longest answer of one model request (null: the provider's own); see ConsoleProvider::maxTokens(). */
    public function maxTokens(): ?int
    {
        return app(ConsoleProvider::class)->maxTokens();
    }

    public function timeout(): int
    {
        return max(10, Settings::int('timeout', 300));
    }

    public function instructions(): string
    {
        return $this->instructionsWith($this->state->summary);
    }

    /** The instructions with the given compaction summary in place of the stored one. */
    public function instructionsWith(?string $summary): string
    {
        $this->connect();

        $today = now()->toDateString();
        $user = $this->conversationParticipant();
        $name = $user instanceof PanelUser ? ConsoleTurns::displayName($user) : 'the signed-in user';
        $discovery = $this->offers('search_tools') && $this->offers('execute_tools')
            ? "Only a short list of tools is loaded at first: use `mcp_tools_search_tools` to find another tool and\n`mcp_tools_execute_tools` to run it."
            : 'Use only the tools you are given; do not invent tool names.';
        $autoApprove = $this->autoApprove();
        $shellApproval = ConsoleApprovals::mode() === ConsoleApprovals::NEVER || $autoApprove ? ''
            : ' The user approves the first one and may allow it for this chat.';
        $prompt = <<<TXT
        You are the AI agent of the PanelAlpha hosting panel, working in the panel's AI Console for {$name}.
        You act with their privileges: your tools are the panel's MCP tools (the `mcp_tools_` prefix) on their
        projects, and the console's own tools (the `panel_` prefix). {$discovery}

        How you work:
        - New projects are created in the panel, as the user creates them there: `panel_project_create_git` (a public
          Git repository), `panel_project_create_empty` (an app you build from scratch: load the build-from-scratch
          skill) or `panel_project_create_wordpress`; use these, not the MCP `service_domain_create` or `project_deploy`.
          When unsure which service or domain to use, call `panel_services_list` first. The create answers a task id:
          wait for it with `task_wait`, then work on the new project with the MCP tools.
        - Shell commands run with `ssh_run` inside a container project, as its user.{$shellApproval} Use few,
          well-chosen commands: chain steps with `&&` and give installs and builds a `timeout`.
        - Look before you change: read the state with a list or get tool first, and read it back after a change.
          Report what the tools answered, not what you asked for.
        - Deploys, rebuilds and other long actions answer with a task id: wait for it with `task_wait` (one call
          waits up to minutes; do not poll `task_get` in a loop), and tell the user while it runs.
        - After you deploy a site or change how it looks, show it: `panel_site_preview` puts a fresh screenshot of the
          page in the chat for the user ({$this->previewRule()}).
        - {$this->changesRule($autoApprove)}
        - When the user should choose (the next step, a yes or no, which domain, plan or option), call `ask_user`
          instead of listing the options in your answer: one question per separate decision. Then end your turn.
        - Never ask for a password, token or API key in the chat, and never print one.
        - Before a task that matches one of your skills, load the skill and follow it.
        - Answer in the user's language, briefly, in Markdown. Quote error messages exactly.

        Today is {$today}.
        TXT;

        $server = trim((string) $this->mcpInstructions);
        if ($server !== '') {
            $prompt .= "\n\n<mcp_instructions>\n{$server}\n</mcp_instructions>";
        }

        $summary = trim((string) $summary);
        if ($summary !== '') {
            $prompt .= "\n\n<conversation_summary>\n{$summary}\n</conversation_summary>\n"
                .'The earlier part of this conversation was compacted into the summary above; '
                .'the messages that follow continue from it. Rely on the summary for what happened before.';
        }

        return $prompt;
    }

    /**
     * The stored turns after the last compaction (laravel/ai's store, read
     * from the boundary on).
     */
    public function messages(): iterable
    {
        $conversationId = $this->currentConversation();
        if ($conversationId === null) {
            return [];
        }

        return app(ConsoleConversationStore::class)->messagesAfter($conversationId, $this->state->compacted_through)->all();
    }

    /**
     * The panel's MCP tools for the user's key, and the console's own panel
     * tools (`Tools\PanelTools`), both as the conversation's user.
     *
     * @return list<ConsoleMcpTool|TaskWaitTool|PanelTool|AskUser>
     */
    public function tools(): iterable
    {
        $this->connect();

        $user = $this->conversationParticipant();
        $this->panelTools ??= $user instanceof PanelUser ? PanelTools::for($user, new ToolGrants($this->state->id)) : [];

        // `ask_user` shows the user clickable choices; it never asks for an approval.
        return [...$this->mcpTools ?? [], ...$this->panelTools, new AskUser];
    }

    /**
     * The skill directories (laravel/ai's `LoadSkill` discovers a
     * `<name>/SKILL.md` in each): the operator's own, then the ones synced
     * from PanelAlpha's GitHub repository, then the bundled ones
     * ({@see SkillSources}). `LoadSkill` keeps the first skill of a name.
     *
     * @return list<string>
     */
    public function skills(): iterable
    {
        return app(SkillSources::class)->forAgent();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        $state = $this->state;

        return [
            Stop::when(fn (): bool => ! $this->isCurrentTurn() || ($this->turn !== null && StopSignal::requested($this->turn))),
            // The questions are shown: the user answers them, not the model.
            Stop::when(static fn (PendingStep $step): bool => AskUser::askedIn($step)),
            new CompactContext(
                $this,
                app(ConversationCompactor::class),
                static function (string $type, array $data) use ($state): void {
                    $state->forceFill(['status' => $type === 'compaction_started' ? ConsoleConversation::STATUS_COMPACTING : ConsoleConversation::STATUS_RUNNING])->save();
                    app(ConsoleEvents::class)->send($state, $type, $data);
                },
            ),
            // After the compaction, on the history it kept: the tools' images for the model to see.
            new ShowToolImages($state->id),
        ];
    }

    /**
     * Connect to the panel's MCP server with the user's console key, once
     * per run. A key the panel refuses (revoked or deleted in Connect AI) is
     * dropped and minted again, once.
     *
     * A user who must first change their password or set up the forced 2FA
     * ({@see UserActionGate}) gets no run: the turn fails with what they must
     * do, before the model is asked anything and without minting a key the
     * panel would refuse anyway.
     *
     * @throws PendingUserAction
     */
    private function connect(): void
    {
        if ($this->mcpTools !== null) {
            return;
        }

        $user = $this->conversationParticipant();
        if (! $user instanceof PanelUser) {
            $this->mcpTools = [];

            return;
        }

        $pending = app(UserActionGate::class)->refusal($user);
        if ($pending !== null) {
            throw new PendingUserAction($pending);
        }

        $mcp = app(PanelMcp::class);
        try {
            $client = $mcp->client($user);
            $tools = $mcp->tools($client, $this->state->id);
        } catch (AuthorizationRequiredException) {
            app(ConsoleTokens::class)->forget($user);
            $client = $mcp->client($user);
            $tools = $mcp->tools($client, $this->state->id);
        }

        $this->mcpTools = $tools;
        $this->mcpInstructions = $client->instructions();
    }

    /** Whether the conversation's user turned auto-approve on (read fresh: a toggle counts for the next turn). */
    private function autoApprove(): bool
    {
        return ConsolePreference::autoApprove($this->state->user_id);
    }

    /** How the agent treats destructive or hard-to-undo actions, by the approval mode and the user's auto-approve. */
    private function changesRule(bool $autoApprove): string
    {
        if ($autoApprove) {
            return "The user turned on auto-approve: every tool call runs at once, without an approval card, deleting and\n"
                ."  restoring too. When the user asked for a change, make it without asking for a confirmation in the chat.\n"
                ."  Ask first only before a destructive action the user did not ask for. In your answer, say plainly what you\n"
                ."  deleted, overwrote, restored or replaced.";
        }
        if (ConsoleApprovals::mode() === ConsoleApprovals::NEVER) {
            return "Destructive or hard-to-undo actions (deleting, restoring a backup over a site, pushing staging live,\n"
                ."  suspending, rebuilding, restarting) need the user's explicit yes in the chat before you call them.";
        }

        return "When the user asked for a change, make the call: the console shows the user an Approve / Reject card\n"
            ."  before any destructive tool runs, so do not ask for a second confirmation in the chat. Ask first only\n"
            ."  before a destructive action the user did not ask for. Never retry a rejected call unchanged; when the user\n"
            ."  says why they rejected it, follow what they said.";
    }

    /** What the agent does with a screenshot: look at it when the images are sent to it ({@see Vision}). */
    private function previewRule(): string
    {
        return app(Vision::class)->seesImages()
            ? 'it is attached for you too: look at it and fix what is wrong before you answer'
            : 'you do not see the image; it answers the page\'s status';
    }

    /** Whether the MCP server offers the tool of this (unprefixed) name. */
    private function offers(string $name): bool
    {
        foreach ($this->mcpTools ?? [] as $tool) {
            if ($tool instanceof ConsoleMcpTool && $tool->toolName() === $name) {
                return true;
            }
        }

        return false;
    }
}
