# panelalpha/ai-console

The AI Console: a chat with an AI agent that works in the panel as the signed-in user. Open **AI Console** in the top menu, ask it to check a site, deploy an app or add a domain, and it does the work with the same tools a Connect AI assistant gets.

## Using it

- **Scope.** The agent acts with the user's privileges and reaches their projects only: not the panel's own project, not another project that runs a panel, not another user's projects. It creates projects the way **Add New** does, on the user's own hosting service and within its plan: from a public Git repository (tested, created, deployed), an empty project it builds an app in (files, installs in the container, deploy), or a WordPress site on a named domain or a free subdomain of the panel's sites domain. It then follows the deploy and checks that the site answers. A private repository is created in **Add New > Deploy from Git** first; the agent works on it from there.
- **The model.** Until one is set the page says so. A single-user panel sets it in **Settings > AI Console** (the console's **Set up model** and its menu lead there), top to bottom: the provider; the API key (stored encrypted, never shown again; left empty it keeps the stored one; Ollama needs none); the base URL, asked for an OpenAI-compatible gateway, Ollama or Azure and otherwise an optional override; the model, listed from the provider as soon as the fields before it are filled (or typed; Azure lists deployments: type the deployment name); the context window and **Compact at** (the share of the window at which the earlier part of a conversation is summarised, 75% by default; picking a listed model fills the window when the provider names it); an optional cheaper model for the summaries; and whether the model sees screenshots. A multi-user panel sets the same in its Admin Area (**Settings > AI Console**), where the administrator also turns the console on for the clients: it stays off there until then, since every client's messages go to the provider on the panel's own key. `settings:set` (below) works everywhere. **Every message is sent to that provider**, with what the agent reads from the projects to answer it: logs, settings, file names.
- **Conversations** are kept until deleted: **History** (the clock icon) lists them newest first, with a mark on one that is running, waiting or failed, and a search box; rename or delete one from its menu (a delete removes its messages and images for good); **New chat** (the plus icon) starts one. Enter sends, Shift+Enter starts a new line; while the agent works the send button is **Stop**, and a stopped turn keeps what it did.
- **Images.** Up to four screenshots per message (PNG, JPEG, GIF or WebP, up to 5 MB each), by the paperclip, paste or drop. A tool's images are shown under the answer, and after a deploy or a change the agent shows a fresh screenshot of the live page (any page of the user's projects, desktop or mobile). The model sees them too, so it can check its own work (see Vision below).
- **What you see.** The answer first; the tool calls folded into one line (`Checked 3 things: …`), each call and its full input and output one click away, a failed call marked. When the agent needs a decision it shows the options as buttons under its answer (`1 of 3`, **Back**, **Next** for several picks, **Other…** to type one) and waits for them.
- **Approving changes.** A tool that changes or removes something (deleting a project, restoring a backup, restarting a container) shows a card and waits for **Approve** or **Reject**; read-only tools and creating a project do not ask. **Allow for this chat** approves the call and lets that tool run without asking for the rest of the conversation (the `3 tools allowed` chip lists and removes them; deleting, removing, restoring and revoking cannot be allowed this way). **Auto-approve changes** (the console's menu) stops the cards altogether, deleting and restoring included, in all of the user's conversations, from the agent's next tool call; an `Auto-approve` mark shows it is on.
- **Long conversations** open at their newest messages and load the earlier ones on scroll. The bar at the top shows how full the context is; near the limit the earlier part is summarised (`Earlier messages summarized`, open it to read the summary) and nothing is deleted. `/compact` summarises now.
- **The AI Console key.** The console reaches the projects with a Connect AI MCP key of its own, `AI Console`, listed in **MCP URL & tokens**, with its tool calls in the **Activity Log**. Deleted or revoked, it is created again on the next message. It works while the panel's MCP switch or IP allowlist keeps outside clients out: those govern what reaches the panel from outside, the console has its own switch.
- **Skills.** Step-by-step guides the agent loads before a matching task (deploy an app, build one from scratch, domains and SSL, troubleshoot a site). PanelAlpha updates them on GitHub and the panel picks the new ones up within the hour; **Settings > AI Console > Skills** lists them with where each comes from and turns the updates off. See [Skills](#skills).
- **Not open to the agent:** the user's Connect AI keys and the panel's settings; they stay the user's to manage in the browser. Everything else the user's own assistant reaches through Connect AI, the agent reaches too.

## How it fits

| Piece | Built on |
|---|---|
| The agent (`Agents\ConsoleAgent`) | `laravel/ai`: `Promptable`, `RemembersConversations` (the SDK's database store), `HasTools`, `HasSkills`, `HasMiddleware`, `#[RepairToolCalls]` |
| Its tools (`Mcp\PanelMcp`, `Mcp\ConsoleMcpTool`) | `laravel/mcp`'s client to the panel's own MCP server (`<panel>/mcp`, `McpRouter`), called in the worker's process (`Mcp\PanelMcpTransport`, `Mcp\PanelMcpServer`, marked `McpRouter::IN_PANEL`) with the user's own Connect AI MCP key (`Mcp\ConsoleTokens`, minted by `McpTokenService`): the panel's tools on the user's projects, with the user's privileges, as their own assistant gets them |
| Console tools (`Tools\*`) | laravel/ai tools of the console's own: creating projects as the Client Area's wizard does, and the site preview. Each runs the Client Area's own services and checks as the conversation's user: `panel_services_list`, `panel_project_create_git` (`OnboardingService::testGitUrl` + `OnboardingDeployService::startFromGit`), `panel_project_create_empty` (`OnboardingDomainStep::createContainer`), `panel_project_create_wordpress` (`OnboardingDomainStep::create` + `WordPressInstallService::start`), `panel_project_status`, `panel_site_preview` (`ScreenshotService::capture`: the project thumbnail's Engine Lighthouse run on any page of the project's main domain, the image kept with the conversation's files and shown through an `[image:<name>]` marker). laravel/ai sends tool results to the provider as text, so the model sees a tool's images through `Vision\ShowToolImages` (below). The MCP key reaches a new project at once |
| Questions (`Tools\AskUser`) | a plain laravel/ai tool, `ask_user`: the agent asks the user to choose (1–5 questions, 2–8 options each, multi-select, "Other…"); the Client Area shows them as chips under its newest answer and sends the picks as the next user message. Never approved (not `Approvable`); a `Stop` middleware of the agent ends the run after the step that showed them (`AskUser::askedIn()`); a refused call goes back to the model |
| Approvals | laravel/ai tool approvals (`Support\ConsoleApprovals`): a tool the MCP server marks `destructiveHint`, or whose name matches `ai-console.approvals.patterns`, pauses the turn until the user approves. "Allow for this chat" (`allow` on the approvals request) adds the call's tools to `ai_console_conversations.allowed_tools`; their later calls run without asking (`Support\ToolGrants`), except the `ai-console.approvals.never_grant` ones. A user's own **auto-approve** (`ai_console_preferences.auto_approve`, `PUT /api/ai-console/preferences`, `Models\ConsolePreference`) lets every call of their conversations run without asking, `never_grant` ones too; it is read at each call (`ToolGrants::autoApprove()`), and the agent's instructions tell it not to ask in the chat either |
| Vision (`Vision\*`) | step middleware after `CompactContext`: when the history ends with tool results naming images (`[image:<name>]`, the conversation's own files only, at most 3, ≤ 5 MB), the step's request gets one user message with them attached (`PendingStep::withMessages()`, so nothing is stored or compacted). `ai-console-vision` (panel setting, then `AI_CONSOLE_VISION`, on by default) turns it off; the `deepseek` and `mistral` drivers are never sent images (no image input; no user turn after tool results), and a model whose step with images fails (laravel/ai's `StepFailed`, not a rate limit or outage) is sent none for a day |
| Skills (`Skills\*`) | laravel/ai `LoadSkill` over the directories `Skills\SkillSources` lists: the bundled `resources/skills`, the set synced from PanelAlpha's GitHub repository (`Skills\SkillsSync`, `ai-console:skills:sync`), the operator's own; see [Skills](#skills). The empty conversation and Settings > AI Console list them |
| Turns (`Runs\ConsoleTurns`) | laravel/ai's `broadcastOnQueue()`: a `BroadcastAgent` job on the `database-long` connection, queue `long`, settled from its `then` / `catch` callbacks. Only the conversation is queued; the MCP client and the user's MCP key are built in the worker |
| Streaming | laravel/ai broadcasts the stream over Reverb on the user's `user.{gravatar_hash}` channel, each event under its own type (`.text_delta`, `.tool_call`, `.tool_result`, `.tool_approval_request`, `.stream_end`, `.stream_failed`, …) with the turn's `invocation_id` |
| Turn state | laravel/ai's events (`Listeners\TracksConsoleTurns`: `StreamingAgent`, `StepCompleted` for the provider-reported usage); the console's own events go out as `.ai_console.<type>` (`Broadcasting\ConsoleEvents`: `turn_queued`, `turn_started`, `turn_finished`, `compaction_*`, `conversation_updated`) with `conversation_id` and `invocation_id` |
| Stop | laravel/ai's `Stop` step middleware on a cache flag (`Runs\StopSignal`) |
| Titles | laravel/ai's `ConversationTitleAgent`, after the first turn |
| Compaction (`Compaction\*`) | laravel/ai#669's recommendation, step middleware: see below |

Many conversations per user: each is a laravel/ai conversation (`agent_conversations` / `agent_conversation_messages`, laravel/ai's own migration and models, participant = the user) with the console's state next to it (`ai_console_conversations`). `Storage\ConsoleConversationStore` extends laravel/ai's `DatabaseConversationStore` only to read the turns after the compaction boundary.

What stays the console's own, and why: the compaction summariser (laravel/ai's `SummarizeAgent` writes an N-sentence prose summary, not a working state to continue from), the `/compact` job (a summary, not an agent run, so not a `BroadcastAgent`), and the MCP transport (the panel's own server, in process).

Reverb's publish limit is raised to 1 MB (`config/reverb.php`): laravel/ai broadcasts a tool's whole result.

## Compaction

The trigger is the context size the provider itself reports: the input plus output tokens of the newest step (`context_tokens`). At `context_window × threshold` the console sends the older history to the model to summarise (`Agents\CompactionAgent`, `Compaction\Summarizer`) and the summary replaces it:

- **before a turn** (`ConversationCompactor::compactStored`): the stored turns before the newest `keep_turns` are summarised and the boundary (`compacted_through`) moves past them;
- **inside a long turn** (`Compaction\CompactContext`, step middleware): the history and the older steps are summarised, and every later step of the run is sent the user message, the newest `keep_steps` steps and the summary (`PendingStep::withMessages()` / `withInstructions()`);
- **on request**: `/compact` (`Jobs\CompactConsoleConversation`).

The agent's `messages()` reads only the turns after the boundary; `instructions()` carries the summary. Nothing is deleted.

## Settings

Panel settings first, then env: `ai-console-driver` / `AI_CONSOLE_DRIVER`, `ai-console-model`, `ai-console-url`, `ai-console-api-key` / `AI_CONSOLE_API_KEY` (encrypted at rest: the provider names it to the host through `PanelSettings::encryptAtRest()`), `ai-console-compaction-model`, `ai-console-context-window` / `AI_CONSOLE_CONTEXT_WINDOW` (4096–2000000) and `ai-console-compaction-threshold` / `AI_CONSOLE_COMPACTION_THRESHOLD` (0.1–0.95; `ConsoleProvider::contextWindow()` / `compactionThreshold()`, which compaction and the context ring use), `ai-console-vision` / `AI_CONSOLE_VISION` (`true` / `false`, `php artisan settings:set ai-console-vision false`). The rest is `config/ai-console.php`. A value outside its range is ignored; `settings:unset` removes one. For example:

```bash
docker exec -u www-data <panel-container> php /app/backend/artisan settings:set ai-console-driver anthropic
docker exec -u www-data <panel-container> php /app/backend/artisan settings:set ai-console-model claude-sonnet-5-5
docker exec -u www-data <panel-container> php /app/backend/artisan settings:set ai-console-api-key <key>
docker exec -u www-data <panel-container> php /app/backend/artisan settings:set ai-console-context-window 200000
```

The drivers: `anthropic`, `openai`, `openai-compatible` (with `ai-console-url`), `gemini`, `mistral`, `ollama`, `openrouter`, `deepseek`, `xai`, `groq`, `azure`. `ai-console-compaction-model` names a cheaper model for the summaries. A single-user panel sets them in Settings > AI Console (`PUT /api/ai-console/settings`), a multi-user panel in its Admin Area's (`PUT /api/admin/settings/ai-console`, which also takes `enabled`); both go through `Support\ConsoleConfiguration`, and the URL is required for `openai-compatible`, `ollama` and `azure` (`ConsoleProvider::URL_REQUIRED`). The switch is `ai-console-enabled` (`Support\ConsoleSwitch`): set, it wins over `AI_CONSOLE_ENABLED`; unset, a single-user panel follows the env and a multi-user one keeps the console off.

The Settings tab lists the provider's models (`GET|POST /api/ai-console/models`, `Support\ProviderModels`, only where the model may be set): laravel/ai has no model listing, so each driver's own list endpoint is asked at the base URL laravel/ai sends turns to (Ollama `/api/tags` + `/api/show`, Anthropic and Gemini paginated, the others OpenAI's `/models`), with a 10 s timeout, cached 5 minutes per driver, URL and key hash. `POST` tries the tab's values before they are saved; an empty key uses the stored one only for the saved driver, and the key is never answered back.

`AI_CONSOLE_MAX_STEPS` (100) caps the model requests of one turn and `AI_CONSOLE_MAX_TOKENS` (0: the provider's default) the answer of each (`ConsoleProvider::maxSteps()` / `maxTokens()`).

## PanelAlpha AI (free)

`ai-console-driver` = `panelalpha` is a model key the PanelAlpha Hub issues to a paired panel (`PanelAlphaAi\*`, through `HubClient::aiKey()`; contract §12 and the Hub team's brief in `packages/hub/docs/`). The Hub decides who gets one and its limits; the key is a LiteLLM virtual key sent with the OpenAI-compatible driver to the Hub's `base_url`, and `ai-console-model` must be one of the Hub's `models` (else its `default_model`).

- **Where.** Settings > AI Console offers it first wherever the product binds the Hub package and has the Hub integration: the Client Area's on Community (paired in its Settings), the Admin Area's on Pro and Business (paired by the main administrator). Multi has no Hub integration, so it is not offered there (`PanelAlphaAi::available()`). Both go through `Support\ConsoleConfiguration`: `PUT …/settings {driver: panelalpha, accept_terms, model?}` needs the terms accepted once (`ai-console-panelalpha-terms`) and fetches the key; `…/models` answers the Hub's list; `…/panelalpha/usage` the period's spend (`GET /api/ai-console/panelalpha/usage`, `GET /api/admin/settings/ai-console/panelalpha/usage`). On a multi-user panel every client's turns use the one key and the account's budget.
- **The key.** Stored encrypted at rest (`ai-console-panelalpha-key`) with the pairing it belongs to, deleted once that pairing is gone, and asked for again past the Hub's `refresh_at` (it rotates the key every 30 minutes; each key outlives its refresh by the longest turn), after the budget resets, at least daily, and with `rotate` after the gateway refused it. A key past `expires_at` is never sent, and the key never reaches a browser.
- **Limits.** Its turns are capped at the Hub's `max_steps` / `max_output_tokens` (else 40 / 4096); LiteLLM's `budget_exceeded` reads as the free limit with its reset date (translatable: `ai-console::console.limit.*`). The failed turn carries `error_code: panelalpha_ai_limit_reached` next to the message (`turn_finished`, `GET /conversations/{id}`), and `upgrade: true` where the message offers the upgrade: on Community while the Hub's `plan` is `free`, never on a demo panel. The Client Area then links its Upgrade there. A client of a paid edition reads "ask the panel's administrator" instead.
- **A demo panel** pairs with no Hub, and asks it for no key or usage: choosing PanelAlpha AI there answers 403 "Not available in the demo.".

## Skills

A skill is a folder `<name>/SKILL.md`: YAML front matter with `name` (the folder's name) and `description` (when to use it), then the instructions. The agent sees every skill's name and description and loads the instructions with laravel/ai's `LoadSkill` tool before a task that matches.

**Where they come from.** A skill of the same name overrides, from lowest to highest:

1. **Built-in**: `resources/skills` in this package (`build-from-scratch`, `deploy-app`, `domains-and-ssl`, `troubleshoot-site`). Always there: the fallback of a panel that cannot reach GitHub or has the updates off.
2. **PanelAlpha (GitHub)**: the folder `panel/skills/` of [panelalpha/agent-skills](https://github.com/panelalpha/agent-skills) on its branch `main`, synced by the panel (below). Only `panel/skills/` is read: the repository's `engine/` skills are written for coding agents that connect to the Engine as its operator, not for the console, which works as a Client Area user (`panel_*` tools, the panel's MCP tools under `mcp_tools_`).
3. **Custom**: the operator's own, `storage/app/ai-console/skills/<name>/SKILL.md` (in the image `/app/data/backend-storage/app/ai-console/skills/`; `php artisan vendor:publish --tag=ai-console-skills` copies the built-in ones there to start from), then the directory `AI_CONSOLE_SKILLS_PATH` names.

So a skill PanelAlpha publishes replaces the built-in one of its name, and an operator's own replaces both. A new name simply adds a skill. **Settings > AI Console > Skills** lists the skills in effect with their source (Built-in, PanelAlpha (GitHub), Custom).

**The GitHub sync.** `php artisan ai-console:skills:sync` runs hourly from the scheduler (at a minute of the panel's own, on one server, never twice at once; `AI_CONSOLE_SKILLS_SCHEDULE` takes a cron expression instead). **Check for updates** in Settings runs it now (three a minute, twenty an hour). It:

- asks the GitHub API which commit the branch points at (`GET /repos/<repository>/commits/<ref>`, `Accept: application/vnd.github.sha`); the commit of the installed set is nothing to do;
- otherwise downloads the archive of that commit (`https://codeload.github.com/<repository>/tar.gz/<sha>`, at most 10 MB) and reads it in memory, taking only `<path>/<name>/SKILL.md`: a name of lowercase letters, digits and hyphens (`^[a-z0-9][a-z0-9-]{0,63}$`), a regular file (no link) of at most 64 KB of UTF-8 text, valid front matter whose `name` is the folder name, with a description and instructions; at most 50 skills. A file that fails is skipped and listed under the status with the reason; any other file (scripts, references, other folders) is never written; a path that climbs out of the archive refuses all of it;
- writes the set to `storage/app/ai-console/skills-remote/<sha>/`, switches the panel setting `ai-console-skills-remote-state` (the pointer, with the commit, the times and the last error) in one write, and deletes every older version but the previous one.

Any failure (GitHub unreachable or rate-limited, the branch or the folder missing, an archive with no valid skill) is logged as a warning and shown in Settings; the current set stays, and the next run tries again. TLS is verified, the requests time out (20 s for the API, 60 s for the archive), and no token is needed: the repository is public. `AI_CONSOLE_SKILLS_GITHUB_TOKEN` (optional) raises GitHub's API limit of 60 requests an hour per address, or reads a private fork.

**It reads `main` as it is, without a signature check, for now.** Whatever is merged to `main` reaches every panel that has the updates on within the hour. Signed releases are planned; until then a panel that must not take unreviewed content turns the updates off or points them at a fork it controls.

**Turning it off.** The switch **Get skill updates from PanelAlpha** in Settings > AI Console (a single-user panel), or `settings:set ai-console-skills-remote false`; the env default is `AI_CONSOLE_SKILLS_REMOTE` (`true`). The panel setting wins over the env. Off, the agent uses the built-in and custom skills at once and the sync asks GitHub nothing; the downloaded set stays on disk for when it is turned on again.

```bash
docker exec -u www-data <panel-container> php /app/backend/artisan settings:set ai-console-skills-remote false
docker exec -u www-data <panel-container> php /app/backend/artisan ai-console:skills:sync
```

**A fork or another branch.** `AI_CONSOLE_SKILLS_REPOSITORY` (`owner/name`, default `panelalpha/agent-skills`), `AI_CONSOLE_SKILLS_REF` (a branch, tag or commit, default `main`) and `AI_CONSOLE_SKILLS_REMOTE_PATH` (default `panel/skills`), for example to try new skills from a test branch of a fork:

```bash
AI_CONSOLE_SKILLS_REPOSITORY=you/agent-skills
AI_CONSOLE_SKILLS_REF=try-new-skills
```

A set synced from another repository, branch or folder than the configured one is not used: after a change the built-in skills apply until the next sync installs the new source's set (run `ai-console:skills:sync` or **Check for updates**).

**Writing one.** Keep it short and in the console's terms: the tool names it really has (`panel_project_create_git`, `task_wait`, MCP tools with the `mcp_tools_` prefix, `search_tools` / `execute_tools` for the rest), the `panel_project_create_*` tools rather than the MCP `service_domain_create` and `project_deploy`, and the user's approval before a change. Try it as a custom skill first (`storage/app/ai-console/skills/<name>/SKILL.md`), then propose it to `panel/skills/` in the repository.

## The thread

`GET /conversations/{id}` carries the newest page of the thread (`ConversationPresenter::PAGE_ROWS`, 30 rows, reaching back to start at a user message) with `has_more` and `cursor`; `GET /conversations/{id}/messages?before=<cursor>&limit=` reads the older pages. Each compaction comes with the page holding the row it ran through (one that names none, with the oldest page). Tool results are clipped to 1500 characters there (`result_truncated`), arguments never; `GET /conversations/{id}/messages/{message}/tool-calls/{call}` answers one whole result (up to 200 KB). All of it is the owner's only (`Conversations::find()`).

## Not offered in this release

The console is not offered unless `ai-console.available` is on (`AI_CONSOLE_AVAILABLE=true`; the default in `config/ai-console.php` is `false`). Off, it is as if the edition left the package out, whatever `AI_CONSOLE_ENABLED` or the stored switch say: `/home` answers `app.ai_console: false` (the Client Area and the Admin Area show none of it), every `/api/ai-console` route and the Admin Area's `/api/admin/settings/ai-console*` answer 404 (a guest still gets 401) and the skills are not synced. The routes stay registered (so the route cache and the MCP tool catalogue do not change) and the tables, settings and conversations stay. To offer it again, set the default to `true`; a test panel sets `AI_CONSOLE_AVAILABLE=true` in its env (the entrypoint renders it into `backend/.env`). The package's own suite runs with it on (`tests/bootstrap.php`).

## Leaving it out

The console is optional per edition: an edition that does not require `panelalpha/ai-console` in its Composer file has none of it – no routes, tables, settings or translations of its own, and src/backend names no class of it. `/home` then answers `app.ai_console: false` (the host reads only `config('ai-console.enabled')`), so the Client Area hides the tab and the Settings tab and sends `/ai-console` to the start page. Where it is installed, `AI_CONSOLE_ENABLED=false` does the same and the API runs no turn (404).

## Tests and analysis

The package's checks are its own, so src/backend's pass without it: `tests/` here (namespace `Tests\AiConsole\`, mapped by `tests/bootstrap.php`) with `phpunit.xml`, and `phpstan.neon` / `psalm.xml` – src/backend's configs plus `src` here. In src/backend, on an install that has the package:

```bash
php vendor/bin/phpunit -c ../packages/ai-console/phpunit.xml
php vendor/bin/phpstan analyse -c ../packages/ai-console/phpstan.neon --memory-limit=2G --no-progress
php vendor/bin/psalm -c ../packages/ai-console/psalm.xml --no-cache
```

src/backend's `php artisan test` runs the suite in its own process while the package is installed and pins these configs to its own (`PackageSuitesTest`); its guards (CA and Engine citations, the Engine contract) read `tests/` here too. `LiveModelTest` runs against a real model only with `AI_CONSOLE_LIVE_DRIVER`, `AI_CONSOLE_LIVE_MODEL`, `AI_CONSOLE_LIVE_KEY` (and `AI_CONSOLE_LIVE_URL`) set.
