# The user API: REST and MCP

The panel has one API: the Client Area's own `<panel>/api` routes, the ones its Vue app calls. A Client Area user
(the owner in the Community edition, any user an edition's `UserApiPolicy` allows) calls the same routes from a
script, and an AI assistant reaches the same operations over MCP:

- **REST** at `<panel>/api`, with a REST key made under My Account → API, sent as `Authorization: Bearer <id>|<secret>`.
  The key signs its user in for that one call, as the browser is signed in, and the route runs as it does for the
  browser: its own middleware, privileges and validation. The OpenAPI document of every route a key may call is
  `GET /api/user-api/openapi.json` (`UserApiDocument`).
- **MCP** at `<panel>/mcp`, with an MCP key made the same way (or approved on the OAuth consent page). The AI Console
  calls the same server in process.

No call is passed on to an Engine, and no Engine token is minted for the user: the panel calls the Engine with its
own Engine token, after its own checks.

## The OpenAPI documents for the website

The document is generated from the routes and the tools, so it changes with the code and never by hand. A panel
serves its own at `GET /api/user-api/openapi.json`, listing what the caller's account can use. For publishing, the
image of each edition writes the whole document of a plan, with no caller and no Engine:

```bash
php artisan api:openapi [--plan=<plan>] [--output=<file>]   # standard output without --output
```

`--plan` is a plan of `PlanFeature::TABLE`, the panel's own when left out: `community` from the Community image,
`single-server-pro`, `single-server-business` or `multi-server-business` from the paid image. A panel refuses the plan
of the other kind (the Community image has no paid package, the paid image no Community package). The document lists
every operation that plan offers to keys (`ClientAreaApiRoutes::onPlan()`): Community's has the owner's server and
settings (`/server/…`, `/community/…`), a paid plan's the paid Client Area's own operations instead, and only a plan
with resellers (`multi-server-business`) the Reseller Area. Pro and Business serve the same routes, so their documents
are the same. The server is `{panel}/api` with `panel` a server variable (default `https://panel.example.com`), and the
same code writes the same bytes, so a release can compare the file with the published one. Each image writes its own
document at release; the paid ones are never kept in this repository.

The Engine's own document is generated from its controllers' OpenAPI attributes by `l5-swagger`: in `core/` of an
Engine checkout, after `composer install`, `php artisan l5-swagger:generate` writes `storage/api-docs/api-docs.json`
(no running Engine needed; its server is the relative `/api`). An installed Engine answers the same document at
`GET /api/api-tokens/openapi` to a token that is not limited to some projects.

## Keys

A key is a Sanctum personal access token of the user (`personal_access_tokens`, `UserApiToken`), made and checked by
the `panelalpha/api-keys` package, which the Admin Area's keys use too. What a key may do is in its abilities
(`PanelAlpha\ApiKeys\Abilities`):

| Ability | Means |
| --- | --- |
| `api`, `mcp` | the surface the key works on: REST or MCP |
| `api:<METHOD /path>` | REST limited to these operations (`api:GET /projects/{application}/domains`); none means every one |
| `mcp:<tool>` | MCP limited to these tools; none means every one |
| `project`, `project:<username>` | the key reaches only these projects (`project` alone: none). Every plan makes such a key, Community included (`PlanFeature::PROJECT_SCOPED_KEYS`) |
| `oauth:<client>` | the panel's own: the OAuth client the key was approved for |

A key of either kind is limited to projects the same way, by the same code: the owner picks them when the key is
made (`POST /api/user-api/tokens`, `projects`: ids or Engine usernames) or later (`PUT /api/user-api/tokens/{id}/projects`,
`projects` sent as a list or `null` for every project); `GET /api/user-api/projects` lists what can be picked
(`username`, `name`, `domain`). Connect AI's routes do the same for its MCP keys (`POST /api/mcp-tokens`,
`PUT /api/mcp-tokens/{id}/projects`); an Engine MCP token made before keeps the reach its Engine holds (422). A project
the user does not reach is a 422, never dropped. A key an OAuth client's approval made keeps the projects chosen on the
consent page. Over REST the key gate refuses another project (403
"This key may not reach that project.") and every operation on no project but the project list, which lists only the
key's projects; over MCP `PanelToolRunner` does the same for the tools. A key without a limit (every key made before
the limit existed) reaches every project of its user, new ones included.

Two columns beside the abilities are never the key owner's to set: `revoked_at` (a revoked key is refused everywhere
and kept for the log) and `allowed_ips` (the addresses and ranges the key works from, set by the administrator).

## REST: what a key may call

Every signed-in route under `/api` that the browser calls, except what only the person at the browser may do
(`ClientAreaApiRoutes::NEVER`, `NEVER_URIS`): the user's own keys, password, two-factor and e-mail, signed-in devices,
revealing a WordPress secret, signing out, any route that asks for the password again, and the routes that are never
a tool (`McpToolCatalogue::excludedRoutes()`, e.g. hiding the access details popup). An operation is named
`METHOD /path`, the route's path without `/api` (`GET /projects/{application}`). A project is the panel's id in the
path (`{application}`, `{instanceId}`, `{accountId}`).

The Engine operations the Client Area had no page for (WP-CLI, SSH, project settings, the CDN, …) and a project's
tasks have Client Area routes of their own (`ProjectToolRoutes`), under `/api/projects/{application}/…`: the Engine
path with each placeholder named after its argument (`/projects/{username}/wp/options/{option}` is
`/api/projects/{application}/wp/options/{option}`), and the tasks at `…/tasks`, `…/tasks/{id}`, `…/tasks/{id}/logs`
and `POST …/tasks/{id}/cancel`. The browser, a REST key and MCP run the same tool there (`ProjectToolController`):
the user's privileges on the project allow the tool's area and access (`ApiPrivilegeMap`), and the arguments come
from the path, the query string and the JSON body (the path wins).

Every tool whose code is the panel's (an Engine operation, a task) holds its
arguments to its input schema before it runs (`ToolArguments`): types, allowed values, lengths, ranges and the
required ones, every misfit named in one 422. A path or query value is read as the type the schema asks (`"5"` for
an integer). Only the arguments a tool declares reach the Engine, a path argument only as one name (no `/`, `.` or
`..`), and every Engine request path is checked before it is sent (`EnginePath`), so no value leads to another
operation or another project. A tool that runs a Client Area route leaves its arguments to that route's own
validation, as the browser's.

## What is checked on every REST call

The key gate (`PanelAlpha\ApiKeys\Gate\ApiKeyGate`, in the `api` middleware group, ahead of `auth`) checks, in order,
and answers a refusal as `{"message": …}`:

1. the key is neither revoked nor expired (401);
2. it is a REST key (`api`);
3. the caller's address is in the key's allowlist;
4. the route is one a key may call (above);
5. the key's operation limit names the route's operation;
6. a key limited to some projects names the route's project, or the route is the project list, which then lists only
   those;
7. the Client Area's own checks (`ClientAreaKeyPolicy`): the user is active, the REST switch and the administrator's
   IP rules (`UserApiGate`), the user may use REST (`UserApiPolicy`), REST is on for the plan of the project, or of
   the service a new project is created on, and 120 calls a minute per key.

Then the route runs as the user, behind the route's own middleware: a change to a project, or to a service's own
hosting, whose service is not active answers 403 "Service suspended" or "Service not active", and so does a read of a
project whose service is suspended or cancelled (the project itself and its thumbnail aside), as in the browser
(`RefuseInactiveServiceWrites`, `ServiceStatusGate`, `ServiceReadGate`; nothing is refused in Community). Every call, refused or answered, is logged with the key, the server and the project
(`UserApiActivity`), and the key's owner sees the log under My Account → API.

## MCP

Every tool is the panel's (`McpToolCatalogue`), and declares its name, area (`TOOLSET`), access (`read`, `write`,
`secret`), whether it deletes and whether it works on one project (`SCOPE`). A `RouteTool` calls its Client Area route
in process, as the user; an `EngineTool` or a task tool runs the code its own route runs. An edition or package adds
tools from its service provider (`McpToolCatalogue::register()`), and a tool without a route gets one. The route
coverage test holds every signed-in Client Area route to a tool, or to a reason it is never one (`exclude()`).

The `<panel>/mcp` door checks the key as REST does (usable, `mcp`, the allowlist, the Client Area's checks); each tool
call is then checked by the router: the key's tool limit, the project the user reaches and the key is limited to, the
plan (the project's, or for a new project the service's), the user's privileges on it, and that a write goes only to a
project whose service is active. A tool's own Client Area route then runs its middleware too, so an account tool on an
inactive service's hosting (a proxy rule) is refused there.

`tools/list` names the everyday tools (`LISTED`) and two more: `search_tools` finds any tool by what it does, and
`execute_tools` runs one or several found tools. A tool's answer is its JSON. A refusal is a tool error with the
reason. A panel tool that does what an Engine tool does carries the Engine tool's name (`wp_plugin_list`,
`container_service_logs`, `project_staging`); a panel name of its own means the panel's tool works differently
(`project_copy` copies through the panel's provisioning, `file_paste` copies or moves). A call by a name the panel does
not define gets one of three answers (`McpToolCatalogue::refusal()`):

- an Engine tool the panel does the same work for under another name: "`<tool>` is the panel's `X`: call that instead";
- an Engine tool no key calls: the reason (see below);
- anything else: "There is no tool `<tool>`: search_tools finds the tools you can call."

## How each operator-level action is handled

Some Engine operations are the server administrator's rather than the project user's. Each one has a panel answer:

| Action | Community (Free) | Paid editions |
| --- | --- | --- |
| Resource limits (`project_update`) | `project_limits_set`, as the Client Area's Limits page sets them | the same, within the plan's ceilings where the plan lets the user change them |
| Create a project (`project_create`) | `service_domain_create` or `project_deploy`, the wizard's own steps | the same |
| Overlay (`project_overlay_get`, `_set`, `_delete`) | the owner's tools | refused: the Admin Area, through its server API |
| Suspend, unsuspend (`project_suspend`, `project_unsuspend`) | refused, as in the paid editions | refused: the Admin Area |
| The server metrics (`metrics_current`, `metrics_history`, `metrics_last_*`, `metrics_latest`) | refused, as in the paid editions | refused: the Admin Area's `server_tools` / `server_tool_call` / `server_api_request` |
| The server's other operations (system, firewall, ModSecurity, IP addresses, the vault's server-wide view and deploy keys, backup storage, ACME, WordPress migrations…; `McpToolCatalogue::ENGINE_SERVER_TOOLS`) | the owner's tools under the Engine's names, REST under `/api/server/…` (`AccountEngineTool`) | refused: the Admin Area's `server_tools` / `server_tool_call` / `server_api_request` |
| A project's secret vault entries (`vault_secret_create`, `vault_secret_list`, `vault_secret_status`, `vault_secret_delete`) | the owner's server tools above, the whole server's vault | MCP only, the project owner's tools under the Engine's names, with the project as `name` (`Vault\VaultTool`): a new entry is always `scope: project` and the project's from the start; the list, status and delete reach only entries the Engine says are the project's, any other is "unknown"; no share reaches them (`ApiPrivilegeMap::OWNER_AREAS`). The secret never passes through the panel: the customer pastes it into the Engine's one-hour form (`url`) |
| A domain's Cloudflare CDN (`cdn_get`, `cdn_purge`, `cdn_security_level_set`) | none: no tool and no route (`McpToolCatalogue::withdraw()`) | the project's tools, with the project's Cloudflare privilege for a change |
| Site password (`project_password_set`, `project_password_unset`) | the project owner's tools | the project owner's tools |
| Project settings (`project_setting_list`, `_get`, `_set`, `_delete`) | the project owner's tools | the project owner's tools |
| Sign-in links (`wp_user_sso_create`, `phpmyadmin_sso_token_create`, `app_user_sso_create`) | the Client Area's sign-in routes, with the project's privileges | the same |
| Attach or set a source (`project_source_attach`, `project_source_set`) | `git_connect`, `project_deploy_upload` or `project_copy` | the same |
| Clone, staging (`project_clone`, `project_staging`) | `project_copy`, `project_staging`, through the panel's provisioning | the same |
| Restore a backup into a new project (`backup_restore_into`) | the owner's tool: the Free panel lists the Engine's projects, so it picks the new one up; `project_create_from_backup` is the wizard's own step | refused: it would make a project the panel has no record of; `project_create_from_backup` makes one on the user's service when its plan allows it, and `backup_restore` restores over the project itself |

"Refused" is an answer, not a silence: over MCP the refusal names the reason; over REST the operation has no route.

## Keys before this model

The user's keys moved to Sanctum's table: the keys made before (`user_api_tokens`) are gone, and their users make new
ones. Panels that ran an earlier version also minted an Engine token per user, Engine and kind behind the user's key
(`UserEngineToken`). None is minted now. The hourly `user-api-retire-backing-tokens` job deletes them from their
Engines and the panel (`BackingTokens::retire()`). A token whose Engine cannot be reached is tried again on the next
run.
