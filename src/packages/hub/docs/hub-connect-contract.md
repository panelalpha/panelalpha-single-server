# Panel ↔ PanelAlpha Hub contract (Community and the paid panel)

This is the API the v1 panel calls on PanelAlpha Hub, and what it expects back. It replaces the missing
`PANEL-LOGIN-CONTRACT.md`. The protocol lives in `panelalpha/hub` (`PanelAlpha\Hub`: `HubClient`, `HubPairing`,
`HubLoginTicket`, `HubDisconnection`, the `hub:report` and `hub:disconnect` commands), shared by
both products: Community (`panelalpha/community`) and the paid Pro/Multi panel (`panelalpha/admin-area-controller`).
Each product binds where the pairing is stored (`Contracts\HubSettings`) and what the panel tells the Hub
(`Contracts\HubPanel`, plus the optional `Contracts\HubHost` and `Contracts\HubInstallation`); the HTTP routes and whom a ticket signs in are its own. The production Hub
(`https://hub.panelalpha.com`) serves it; this package never changes the Hub.

| | Community | Paid (Pro, Multi) |
|---|---|---|
| `product` | `single-server-community` (since 2026-11-19; `single-server-free` from 2026-10-30, `single` before; the Hub accepts both `single-server-*` values as the same panel since its 727b0418, 2026-11-17) | the edition the licence server names for the licence (2026-11-26, the signed licence's `license.edition`): `single-server-community`, `single-server-pro`, `single-server-business` or `multi-server-business`; `single` / `multi` (the plan's `multi_server`) until the licence names one, and before (§2) |
| `app_id` (2026-11-26) | the `app_id` setting | the `app_id` setting (the same host `settings` table) |
| `license_key` | `null` | the `licensekey` system setting (`null` when empty) |
| Report `apps` | the synced projects | Pro and Business: every project of the panel (2026-12-02; `[]` before); Multi: no report |
| Pairing stored in | `settings` | `system_settings` |
| Connect | setup wizard step 1, Settings → PanelAlpha Connect: `/api/community/hub/{status, start, complete, cancel, disconnect}` | the configuration wizard `/api/admin/configurator/hub{, /start, /complete, /cancel}`; the Admin Area settings `/api/admin/settings/hub{, /start, /complete, /cancel, /disconnect}` (backend only, 2026-10-30; only the main admin may pair, §8) |
| Ticket login | `GET /api/hub-login/start`, `POST /api/hub-login` (the Client Area's one user) | `POST /api/admin/hub-login` (the main admin; Pro only, the plan's `admin_hub_login`) |
| Upgrade link (§11) | `POST /api/community/upgrade/start` | – |
| Go catalog token (§10) | `go-token`, signed, while paired (none unpaired) | `go-token`, signed while paired, else unsigned with the `app_id` when the panel has a licence key; the older calls on a Hub without it |
| Report details (§6: `resource_usage`, `engine_version`, `host`, rates, app facts) and events (§6a) | sent | Pro and Business: sent, the same as Community (2026-12-02); Multi: – (no Hub integration, no `hub_events` rows) |
| PanelAlpha AI key (§12) | Settings → AI Console in the Client Area (`PUT /api/ai-console/settings`, `driver: panelalpha`) | Pro and Business: Settings → AI Console in the Admin Area (`PUT /api/admin/settings/ai-console`, `driver: panelalpha`); Multi: – (no Hub integration) |

In Community, Connect is the first option on step 1 of the setup wizard (the local form is the other); the panel talks to the
Hub when the visitor connects, and the report runs only while the panel is paired. The Hub origin is `hub.url` =
`HUB_URL` (default `https://hub.panelalpha.com`), called `{hub}` below. All bodies are JSON (`Accept: application/json`). The panel does
not follow redirects and uses a 15 s timeout (5 s for `poll`).

## 1. Flow

1. The panel creates a **connect request** (§2) and gets a `device_code` (secret, panel only), a `user_code` and a
   `link`.
2. The browser is sent to `link` with `&state=<random>` appended. The user signs in on the Hub and approves or denies.
3. The Hub sends the browser back to `<admin_url>/hub-connected?state=<state>&result=approved|denied` (§4).
4. The panel checks `state`, polls the request (§3) and stores the pairing `{server_id, server_secret}`. While the
   first-run setup is still required (no user yet), the same step also creates the admin from the Hub user who approved
   (`user`, §3), saves the server name and sends the first report, all in one transaction, and signs the admin in.
5. From then on the panel sends a signed **report** (§6), right after pairing and every five minutes.

## 2. Create a connect request

`POST {hub}/api/panel/v1/connect-requests` (unsigned)

```json
{
  "product": "single-server-community",
  "panel": {
    "version": "2.0.0",
    "admin_url": "https://panel.example.com",
    "hostname": "box.example.com",
    "ip": "203.0.113.7"
  },
  "license_key": null,
  "app_id": "0f8fad5b-d9cb-469f-a165-70867728950e"
}
```

- `product` is the panel's edition (`HubPanel::product()`): `single-server-community` in Community; in the paid
  product the edition the licence server names for the licence (2026-11-26): the verified licence's `license.edition`,
  which the panel stores as `licensedata.edition` and forwards without mapping a tier itself
  (`single-server-community`, `single-server-pro`, `single-server-business`, `multi-server-business`). Until a licence
  names one, the legacy `single` (or `multi` for the plan's `multi_server`), which the Hub accepts as Single Server
  Business and Multi Server Business, as the paid product sent for every tier before.
  `license_key` is `null` in Community and the panel's licence key in the paid product.
- `app_id` (2026-11-26) is the panel's own install id (§11): the same UUID v4 in every call, in both products (the
  host's `settings` table, `ClientArea\Settings\PanelAppId`; one is made and kept when the row is missing). The Hub
  picks the panel's GO! plan by it from the licence server (free or paid), so a panel moved from a paid edition to
  Community still gets the free GO! token once it connects. It is sent by a panel that implements the optional
  `Contracts\HubInstallation` (both products do) and left out entirely when the panel has none, so a Hub that does not
  know it yet ignores it.
- `panel.admin_url` is the **origin** (scheme, host, optional port; no path) of the area the user is on. It is
  where the Hub returns the browser (§4). In Community a signed-in user's own address is used; for a guest (the setup wizard)
  the client value is ignored and the panel's own base URL (`PanelUrl::base()`) is sent, so an unauthenticated caller
  cannot point the approver's browser at another origin. The paid product sends the admin's address, else the Admin
  Area's own (`adminapp.url`).
- Community: `panel.hostname` and `panel.ip` come from the Engine's `system/info` (`default_ipv4`); when the
  Engine is unreachable the panel sends the `admin_url` host and `""`. The host name is the server's own, never a
  container's (2026-11-19): `host.hostname` when it is a full name, else `cert_domain` (the name the Engine holds a
  certificate for, the server's own name the panel starts on), else a bare `host.hostname` except `engine` (the
  Engine reads it from its Docker daemon, which names its own container when it runs in one), else the `admin_url`
  host. Paid: `HOST_HOSTNAME`, else the `admin_url`
  host, else the container's host name, and the `host_ip_address` system setting.

**201 Created**

```json
{
  "device_code": "…",
  "user_code": "ABCD-1234",
  "link": "https://hub.panelalpha.com/connect/ABCD",
  "expires_in": 900
}
```

- `link` must be on the configured Hub origin (same scheme, host and port), or the panel refuses it (502 to the
  browser).
- `expires_in` is in seconds. The panel assumes 900 when it is missing and clamps it to 60–1800.

**Errors:** `429` (too many attempts) is shown as "try again in a minute". Any other non-201 is shown as a refusal:
`{"error":"invalid_address"}` (the panel needs a public IP and an `https://` URL) or `{"message":"…"}`, which the
panel shows as given.

## 3. Poll and cancel

`POST {hub}/api/panel/v1/connect-requests/poll` (unsigned), body `{"device_code":"…"}`

**200 OK, approved**

```json
{
  "server_id": "srv_1",
  "server_secret": "…",
  "hub_url": "https://hub.panelalpha.com",
  "account": { "name": "Acme" },
  "approved_by": "a***@example.com",
  "user": { "id": 128, "email": "ada@example.com", "name": "Ada Lovelace" }
}
```

- `server_id` and `server_secret` must both be non-empty, or the panel treats the answer as incomplete.
- `hub_url` is stored only when it is on the configured Hub origin; otherwise `HUB_URL` is used. Only its origin is
  kept (any path is dropped), because the report path is signed without a base path (§6).
- `account.name` is shown in the wizard; it may be missing.
- `user` (`PANEL-LOGIN-CONTRACT.md` 1.4, Hub `e909f456`, live since 2026-11-06) is the Hub user who approved the
  request, the same person a login ticket for them names: `id` is the ticket's `sub` (a number here, a string there),
  `email` their own address, trimmed and lowercase, exactly what their ticket carries, `name` their display name (may be
  empty). It is `null` when the Hub has no real email for them (an impersonated Hub session) or their account is gone.
  The panel reads it with `PanelAlpha\Hub\HubConnectedUser`: a missing key, a non-object or an invalid email is no
  user; an empty name becomes the part before the `@`. Only its `id` is stored, with the pairing (`hub.user_id`, as a
  string; `HubPairing::hubUserId()`): it is the one `sub` a login ticket may name (§8). The rest is kept in memory
  only (the answer holds `server_secret`).
  `approved_by` is masked and only for display; the panel does not read it. The Hub never sent the `approver` field the
  panel read until 2026-11-06, so a Community setup through Connect always ended "unsupported".
- **Community:** every pairing needs a `user` with an integer `id`: an approved answer without one (an impersonated Hub
  session, an older Hub) is not completed, from the setup wizard or from Settings, and the request is cancelled on the
  Hub (`status: unsupported`). While the setup is required, `user` becomes the setup admin (`password_generated`),
  in the same transaction as the pairing and the first report, and the admin is signed in. Once
  the setup is done, `user` only names who connected the panel (`Connected to PanelAlpha` in the application log,
  with `by`): Community holds one user, so it never creates a second one, and never changes the one it has.
- **Paid (Admin Area):** `user` only names who connected the panel, as the `PanelAlpha` resource of the
  `admin.wizard.hub.complete` activity entry. No admin is created from it: the Admin Area's Hub login signs in the main
  admin (§8), so an admin made for the Hub user's email would never be the one a ticket lands in.
- **Assumption:** the panel trusts the Hub to have verified `user.email`: it arrives over the same channel and at the
  same moment as `server_secret`, and the setup admin is created with `email_verified_at` set.
- **Differences from the Hub team's brief** (decided 2026-11-06): the brief
  has every pairing find or create an admin by `user.email` and log nobody in. Community creates its admin only during the
  first-run setup (it cannot hold a second user, which the brief asks the panel to tell the Hub team), and signs it in
  there, as nobody else is signed in yet. The Admin Area creates none (above). The installer's `--hub-code` claim is
  §5a (Community only); the installer itself, and its `y/N` line, are not part of this repository.

**Pending and final answers** (any 4xx body with an `error`):

| Answer | Panel behaviour |
|---|---|
| `{"error":"authorization_pending"}` (400) | Keep polling, 1 s apart |
| `{"error":"slow_down"}` (400) | Keep polling, 3 s apart |
| `{"error":"access_denied"}` (400) | Final: shown as denied |
| other 4xx except 429 (`expired_token`, unknown code) | Final: shown as expired |
| 429, 5xx, transport errors | Retried until the deadline |

The panel polls for at most 10 s per browser return, then answers "not confirmed yet"; the user can retry with the same
`state` until the request expires.

`POST {hub}/api/panel/v1/connect-requests/cancel` (unsigned), body `{"device_code":"…"}`. Sent when the user is denied
or cancels. The answer is ignored, and an unconfirmed request expires on the Hub anyway.

The panel may also cancel **after an approved poll** when it did not send the first report: the approved answer had no
`user` with a valid email (Community's first-run setup), or a local setup finished first and won the race (the panel
answers 409). The Hub then drops the unconfirmed pairing.

It also cancels, and forgets the pairing, when anything else fails inside the setup transaction (a database or settings
write error): the rollback leaves nothing on the panel, and the browser gets `expired` ("Start again").

## 4. Browser return

The Hub redirects the browser to

```
<admin_url>/hub-connected?state=<state>&result=approved|denied
```

- `state` is the value the panel appended to `link`. The Hub passes it back unchanged. The panel compares it with
  `hash_equals`, accepts it once, and keeps it only in the visitor's session (a guest during the setup). A mismatch is "This connection was
  not started here."
- A second return of the same session while one is still polling (second tab, double click) answers
  `409 {"message":"…","code":"confirming"}` without polling; the `state` is not spent and the wizard offers "check
  again". Any other 409 from `complete` means the setup is already done.
- `result` other than `approved` is treated as denied.

## 5. Device-code lifetime

The panel keeps the request for `expires_in` seconds (default 900) from creation. After that the return is shown as
expired and the user starts again. The panel never sends `device_code` to the browser and never logs it.

## 5a. Install code (2026-11-09, Community)

The one-line installer's `--hub-code` (Hub contract 1.7). The installer deploys the panel with
`PANELALPHA_USER_EMAIL`, `PANELALPHA_USER_PASSWORD` and `PANELALPHA_HUB_CODE`; at the first boot the entrypoint runs
`php artisan hub:claim-install-code <email>` with the code and the password on stdin, once (the marker
`/app/data/hub-install-code-claimed` is written before the call), and only while the setup is still required.

```
POST /api/panel/v1/install-codes/claim
{"code":"WDJB-MJHT","email":"ada@example.com","product":"single-server-community",
 "panel":{"version":"…","admin_url":"https://panel.example.com","hostname":"box.example.com","ip":"203.0.113.7"},
 "app_id":"0f8fad5b-d9cb-469f-a165-70867728950e"}
```

- `product` and `app_id` (2026-11-26) are as in §2: `app_id` is left out when the panel has none.
- `email` is the panel's addition to contract 1.7: the Hub accepts the code only for its creator's email and answers
  `invalid_grant` otherwise, as for an unknown code. A Hub that does not know the field ignores it.
- `200`: the poll's answer (§3). Its `user.email` must equal `email` and `user.id` must be set, or nothing is stored
  (the id is the pairing's `hub.user_id`, §8). The admin is created from
  `user` with the installer's password (a generated one without it), the server name is the Engine host name, then the
  pairing and the first report, in one transaction (§3 "Activating"); a 401 on that report rolls it all back.
- Any refusal (`400 invalid_grant` / `expired_token`, `422 invalid_address` / `wrong_product`, `429`, 5xx, no network)
  changes nothing: one attempt, no retry. The entrypoint's first-user step then creates the admin from
  `PANELALPHA_USER_*`, unpaired, and the owner connects later from Settings.
- Exit codes: 0 connected, 2 refused, 3 the setup was done already, 1 an unexpected failure. The code, the password
  and `server_secret` are never printed or logged.

## 6. Signed report

`POST {hub}/api/panel/v1/report`, sent right after pairing and by `hub:report` every five minutes (`onOneServer()`,
`withoutOverlapping()`) while the panel is paired. It does nothing when the switch is off or the panel is unpaired.

**Headers**

| Header | Value |
|---|---|
| `X-Server-Id` | the pairing's `server_id` |
| `X-Timestamp` | Unix time in seconds, as a string |
| `X-Signature` | `hex(HMAC-SHA256(server_secret, canonical))` |

**Canonical string**, four lines joined by `\n`, with no trailing newline:

```
POST
api/panel/v1/report
<X-Timestamp>
<hex sha256 of the raw request body>
```

The path has **no leading slash**: it is the Hub's `$request->path()`. The hash covers the exact bytes sent; the panel
encodes JSON with unescaped slashes.

**Body**

```json
{
  "apps": [{
    "id": "12", "name": "shop", "type": "custom", "status": "active", "public_url": "https://shop.example.com",
    "domain": "shop.example.com", "created_at": "2026-09-14T08:21:00Z", "framework": "Next.js", "healthy": true,
    "allocation": { "cpu_cores": 1.5, "memory_bytes": 1073741824, "disk_bytes": null },
    "usage": { "cpu_percent": 8.4, "memory_bytes": 412090368, "memory_limit_bytes": 1073741824 },
    "disk": { "bytes": 3221225472, "files_bytes": 2684354560, "measured_at": "2026-11-19T08:45:00Z" },
    "containers": [{ "name": "shop-app-1", "service": "app", "cpu_percent": 6.1, "memory_bytes": 301989888, "memory_limit_bytes": 1073741824 }]
  }],
  "panel_version": "2.0.0",
  "admin_sso_supported": true,
  "admin_url": "https://panel.example.com",
  "product": "single-server-community",
  "app_id": "0f8fad5b-d9cb-469f-a165-70867728950e",
  "resource_usage": {
    "cpu_percent": 12.5, "ram_percent": 41.0, "disk_percent": 28.3,
    "cpu_cores": 4, "ram_total_bytes": 8589934592, "disk_total_bytes": 107374182400,
    "net_in_bps": 184320, "net_out_bps": 921600, "disk_read_bps": 40960, "disk_write_bps": 204800
  },
  "engine_version": "2.3.1",
  "host": {
    "hostname": "srv1", "os": "Ubuntu 24.04.3 LTS", "kernel": "6.8.0-85-generic",
    "uptime_seconds": 864000, "public_ipv4": "203.0.113.7"
  }
}
```

- `product` is as in §2. Since 2026-12-02 the paid single-server panel (Pro and Business) sends the same body as
  Community, built by the same Client Area code (`ClientArea\Hub\HubApps`, `ClientArea\Hub\HubServer`); before, its
  `apps` was always `[]` and it sent none of the details below. Multi sends no report (`hub:report` does nothing there).
- `app_id` (2026-11-26) is as in §2, beside `product`, and left out when the panel has none: the Hub reads the GO!
  plan by it on every report, so a panel whose licence changed gets the right plan without connecting again.
- `apps` is built from the panel's synced projects (no Engine call but `containers`, below), every one of
  them in every report (at most 500; never in pages: the Hub takes the list as the panel's current set, so an app
  missing from it is gone; Community: the Client Area's projects; Pro and Business: every project of the panel,
  whichever client owns it or none, oldest first; the panel's own project and the templates are never listed), each `{name, type, status}`
  as strings (`type` is `other`, the Engine's own word for an app it cannot tell, while not detected: the Hub
  requires a type, and an empty one is no type to it), plus `public_url` (below). `name` is the name the Client Area
  shows: the project's own name, else its Engine username, else its domain, cut to 255 characters; it is never empty,
  because the Hub refuses the whole report (422) for an empty `apps.*.name` and a pairing whose reports all fail is
  never confirmed there. With no projects it is `[]`, and the report is still sent: the Hub
  treats the panel as connected from its first signed report.
- `public_url` (Community 2026-11-17; Pro and Business 2026-12-02): the site's address (`https://` + the mirrored domain), left out for a project
  without a domain or with one longer than the Hub's 255 characters, so the Hub links the app like an app on a
  connected Engine.
- `resource_usage` and `engine_version` (Community 2026-11-17; Pro and Business 2026-12-02): what the Hub shows for a connected Engine, read from the
  panel's own Engine – `metrics/current` (`cpu/ram/disk_usage_percent` -> `*_percent`, 0-100, one decimal) and the
  `system/info` host facts (`cpu_cores`, `memory_total_bytes` -> `ram_total_bytes`, `disk_total_bytes`) and `version`.
  A value the Engine does not answer is `null`; `resource_usage` is left out when none is known and `engine_version`
  when unknown. An Engine that is down never stops the report.
- The panel-details additions (Community 2026-11-19, Pro and Business 2026-12-02; the Hub team's brief, so a panel's Hub page matches an Engine's), all
  optional to the Hub, which ignores what it does not know yet; each value is `null` when unknown. `host` is the
  optional `Contracts\HubHost`, which both products implement (Multi sends no report):
  - `resource_usage` percentages are the **averages of the last five minutes** (the report's interval): the last five
    one-minute buckets of the Engine's `metrics/history?range=1h`, a bucket without samples left out; a percentage the
    history has none of comes from `metrics/current` as before. `net_in_bps`, `net_out_bps`, `disk_read_bps` and
    `disk_write_bps` are the same averages, in whole bytes per second, under the Engine's own names; a negative
    average (a counter that wrapped or reset) is `null`, never a negative or a `0`.
  - `host`: the server, from the Engine's `system/info` – `os`, `kernel`, `uptime_seconds`, `hostname` (the server's
    own name, as `panel.hostname` in §2, `null` when there is none) – and `public_ipv4` (`host.ipv4`, else
    `default_ipv4`). Left out when the Engine names none of it.
  - `apps.*.id`: the app's Client Area id (`applications.id`, SQLite `AUTOINCREMENT`, so never reused), the one
    in `/projects/{id}`, in the events (§6a) and in a login ticket's `target.app` (§8). `domain` is the domain the
    Client Area shows (left out when longer than 253 characters), `created_at` when the project was created (the
    Engine's time, else the panel's request).
  - The Engine facts of an app come from the mirror's copy of `projects/all`, refreshed every minute, and only while
    that copy is at most five minutes old (an Engine that is down sends no stale usage or health): `framework`
    (`app.label`, else `app.framework`), `healthy` (`details.health_healthy`: the Engine's last health check, after
    each deploy and every six hours), `allocation` (`config.cpu_limit` CPUs, `memory_limit` and `disk_space_limit`
    MB in bytes, `null` = no limit of its own), `usage` (the project's last sample; `cpu_percent` is a share of
    **one** core) and `disk` (measured by the Engine every 15 minutes: `bytes` = `total_bytes`, `files_bytes` and
    `measured_at`). The Engine's `docker_bytes` (the project's own Docker: images, volumes and its databases' data) is
    not the Hub's `database_bytes`, and the Hub stores no key it does not know, so it is not sent.
  - `containers`: each container's latest sample (`projects/{u}/containers/metrics`) as `{name, service,
    cpu_percent, memory_bytes, memory_limit_bytes}`, sorted by `service`, then `name`, and at most 50 per app (the
    Hub's cap), `service` cut to 128 characters, only for a running container project with fresh facts, at most 50
    such reads per report; the only per-app Engine calls of the report. The fixed order keeps the same containers
    in every report whatever order the Engine lists them in, so their charts on the Hub (keyed by `service`) go on.
  - `HubClient` keeps every app item within the Hub's 12 KB (2026-11-24; 4 KB before), containers included and
    measured as the Hub measures it (PHP's default JSON, every key counted): 50 containers with long names come to
    about 9 KB. An item still over it loses its last containers one by one, so only as many go as must and the ones
    kept are the same each time; with none left to drop, `disk`, `usage`, `allocation` and `framework` go in that
    order. One large app never makes the Hub refuse the whole report, and 500 items at the cap stay below the Hub's
    6 MB per report (`413` over it, before any other check).
- `admin_url` is the panel's current admin origin (`HubPanel::adminUrl()`: Community's Application URL, else `APP_URL`; the
  paid Admin Area URL), so the Hub follows a panel that moved – a Settings URL change or the Engine renaming its domain
  (2026-11-07; before, it was the origin stored at pairing time, which went stale). The stored origin is sent only when
  the panel names none. `admin_sso_supported` is `true`: both products accept Hub login tickets (`POST /api/hub-login`,
  `POST /api/admin/hub-login`, contract 2.3).

**Answers**

- `2xx`: accepted.
- `401`: the Hub does not know this pairing (revoked, or a bad signature). The panel **forgets the pairing** (deletes
  all six `hub.*` settings) and stops reporting. **Except for the clock:** the Hub refuses an `X-Timestamp` more than
  300 s from its own time with the same bare 401. When the answer's `Date` is more than 240 s from the panel's clock,
  the panel keeps the pairing, stores the difference (`hub.clock_skew`, seconds the panel is ahead, negative behind)
  and shows it: `clock_skew_seconds` in the pairing summary (`GET /api/community/hub`, the Admin Area's Hub settings),
  the `hub:report` / `hub:events` warning, and the GO! and PanelAlpha AI errors. Events wait. The next accepted signed
  call clears it. This holds for every signed call below (`events`, `credential`, `go-token`, `ai-key`). If this is the answer to the first report, the wizard shows the
  connection as a failure on step 1; during the Connect setup nothing is kept (no admin, no pairing).
- `422`: the Hub refused the whole report and stored nothing of it (no usage, no apps, no last-report time, so ten
  minutes of refused reports show the panel in connection error there). It is logged with the fields its `errors`
  names (`apps.3.id`; the names only, never the messages); the next run, five minutes later, sends a new report.
  The panel keeps every value within the Hub's limits so a report is not refused: the percentages 0-100, the rates
  and counts 0 or more, `host.public_ipv4` an IPv4 address or `null`, `host.os` / `host.kernel` at most 128
  characters, `engine_version` at most 64 (left out when longer).
- Any other non-2xx: logged as a warning with the status and the `error` code only, never the body, the secret or the
  signature. The pairing is kept and the next run retries.

## 6a. Monitoring events (2026-11-19, Community; 2026-12-02, Pro and Business)

`POST {hub}/api/panel/v1/events`, signed like the report (§6, path `api/panel/v1/events`), body
`{"events": [...]}` with at most 200 events:

```json
{ "event_type": "app_down", "app_id": "12", "app_name": "shop", "reason": "The app is not running.", "occurred_at": "2026-11-19T09:12:30Z" }
```

- The panel records an event in its `hub_events` table (`PanelAlpha\Hub\HubEvents`, migration in `panelalpha/hub`)
  only while paired, with the pairing's `server_id`; `hub:events` sends them every minute (`onOneServer()`,
  `withoutOverlapping()`), oldest first, at most five batches a run. A sent batch is deleted. An event of an earlier
  pairing is deleted, never sent to the next one. While the Hub cannot be reached at most the newest 1000 wait.
- `occurred_at` is when it happened (ISO 8601 UTC), so a buffered event keeps its own time. The Hub dates an event
  more than 30 days old at its arrival, so the panel deletes one that waited that long instead of sending it.
  `app_id` is the report's `apps.*.id` (an id outside the Hub's `^[A-Za-z0-9._:-]{1,64}$` is left out), `app_name`
  its `name`. `reason` is one plain sentence the customer sees (whitespace squished, at most
  1024 characters); the panel only sends its own fixed sentences, never an Engine message.
- Only the types the Hub accepts (`MonitoringEventType`): `app_down`, `app_up`, `app_install_started`,
  `app_install_succeeded`, `app_install_failed`, `app_removed`, `backup_succeeded`, `backup_failed`. Never
  `server_down` / `server_up`: the Hub records those itself from missed reports.
- Answers: `2xx` sent; `401` the pairing is forgotten (and its events with it); `422` the Hub refused the whole
  batch: the events its `errors` names (`events.3.event_type`) are dropped and the rest go again in the next batch,
  a body without them; when it names none of them the batch is dropped, so the same body is never sent twice. Logged
  with the count, the number dropped and the field names. Anything else, or no answer, keeps the batch for the next
  run (logged with the status and `error` code only).
- What the panel records: the Client Area's listeners (`ClientArea\Hub\RecordHubAppChanges`,
  `RecordHubAppNotifications`) record into the product's `ClientArea\Contracts\HubMonitoring`, the same in Community
  and, since 2026-12-02, in Pro and Business (`community`'s and `admin-area-controller`'s binding, each over this
  package's `HubEvents`). Multi records nothing, even with an older pairing still stored, and its `hub:events` sends
  nothing (it has no Hub integration since 2026-11-26).
  - After every sync of the Engine (each minute, `EngineProjectsSynced`) the apps are compared with the previous
    sync: `app_down` when an app's container is not running (`app.status` `down`) or its last health check failed
    (`live` with `health_healthy` false), `app_up` when it runs again and that check did not fail; a building, never
    deployed or suspended app keeps its last state. `app_removed` when an app left the panel (deleted here or on the
    Engine). The first sync after pairing only sets the baseline; a project still being created (`pending`) is not
    an app yet, so a create the Engine rolled back is no removal.
  - An install ends with the Client Area's `user.instance.installation_finished` / `_failed` (a deploy at
    onboarding, a WordPress install or import, a copy): `app_install_succeeded` / `app_install_failed`. Its
    `app_install_started` goes with the outcome, timed at `panel_created_at`, once per app and only for a project the
    panel created in the last day. A project created without a following install sends no install events.
  - A manual backup ends with `user.instance.backup.create_finished` / `_failed`: `backup_succeeded` /
    `backup_failed`. The Engine's scheduled backups are not followed by the panel, so they send none.

## 7. What the panel stores

Settings (`settings` table in Community, `system_settings` in the paid product, where a forgotten value is stored empty;
`Contracts\HubSettings`): `hub.server_id`, `hub.server_secret` (encrypted with the app key), `hub.hub_url`,
`hub.account_name`, `hub.connected_at`, `hub.admin_url`. The panel counts as paired when `hub.server_id` and
`hub.server_secret` are both non-empty. Forgetting the pairing deletes all six. The panel does not store `user`
(§3): only the setup admin's user row carries it.

## 8. Login with a Hub ticket (2026-10-15)

Both products accept the Hub's login tickets (`PANEL-LOGIN-CONTRACT.md` 2.1-2.3; kept for Free and
Pro, not Multi). The paid Admin Area's `POST /api/admin/hub-login` signs in the panel's main account only – the oldest
active admin with full access – only with the plan's `admin_hub_login`. No setting or command chooses another admin:
the old panel's `hub-login-admin-id`, `hub:login-admin` and `PUT /api/admin/settings/hub/login-admin` are gone (since
2026-11-07), and only that main account may connect, re-pair or disconnect the
panel: `/api/admin/configurator/hub{, /start, /complete, /cancel}` and `POST /api/admin/settings/hub/{start, complete,
cancel, disconnect}` answer 403 to any other admin, whatever its permissions. Community:

- `GET /api/hub-login/start` (guest; 404 unless paired and single-user): keeps a 32-character `state` in the visitor's
  session for 10 minutes and answers `{url: "<hub_url>/panel-login?panel=<server_id>&state=<state>[&provider=google]"}`.
- The Hub sends the browser to `<admin_url>/hub-login#ticket=<jwt>`; the Client Area posts `POST /api/hub-login
  {ticket}`. The ticket is HS256 over `{iss: hub_url, aud: server_id, sub: <Hub user id>, email, name, jti, iat, exp, state?}` with
  the `server_secret` (`PanelAlpha\Hub\HubLoginTicket`, shared with the paid Admin Area); `exp`
  and `iat` allow 30 s, `exp - iat` may be at most 300 s (`lifetime`), a `jti` is accepted once and remembered for 5
  minutes or until the ticket expires, whichever is later, and `state` must equal the session's when the panel
  started the login (and be absent when the Hub did). `sub` must be a non-empty string and `email` a valid address; the
  ticket the Hub signed before 2026-10-28 (`sub: "main_admin"` with `by`) is refused.
- When the pairing names its Hub user (`hub.user_id`, §3), `sub` must equal it (`sub_not_paired_user`): a ticket the
  Hub issues to anyone else for this server (a team member, a support session) is refused. Free offers the Hub login
  (`app.hub_login`, `/start`, `POST /api/hub-login`) only for such a pairing; a pairing stored before 2026-11-17 has no
  `hub.user_id` and offers none until it is connected again. The paid Admin Area stores no id yet, so its tickets are
  checked as before.
- "Open in panel" on one app (2026-11-19, Community): a ticket may carry `target: {"app": "<id>"}`,
  the report's `apps.*.id`. After the login the answer is `{"success": true, "redirect": "/projects/<id>"}`, the
  Client Area going there instead of the dashboard. The id is looked up in the panel's own mirror (no Engine call);
  only the id found there makes the path. An unknown id, anything but a plain decimal id, or no `target` answers
  `{"success": true}` as before.
- A valid ticket signs in the panel's only user (its main account), **without 2FA** (the Hub's sign-in is the check), regenerates the
  session and logs `user.login_from_hub`. The session is not password-confirmed, so the 2FA routes answer 423 until
  the owner signs in with the password. Every failure is the same 422 "This login link is not valid any
  more. Log in again from PanelAlpha.". Both routes share the old `hub-login` limit (30 a minute per route and IP).

## 9. Disconnect (2026-10-15)

`php artisan hub:disconnect` (the operator, both products), Community's Settings → PanelAlpha Connect
(`POST /api/community/hub/disconnect`, refused with 409 while the signed-in user's password is generated) and the paid
Admin Area's `POST /api/admin/settings/hub/disconnect` (`panelalpha/hub`'s `HubDisconnection`): when paired, the
panel sends the signed `POST /api/panel/v1/disconnect` (empty JSON object, the §6 headers) and forgets the pairing
whatever the answer (an unreachable Hub is logged). From then on tickets are refused; connecting again is Settings →
PanelAlpha Connect (Community) or the Admin Area's Hub settings (paid).

## 10. Credential for PanelAlpha Go (2026-11-17; licence key 2026-11-26; `go-token` 2026-11-27)

The onboarding's PanelAlpha Go source reads PanelAlpha Go's catalog API (`{go}/api/catalog/v1`, `go` = `hub.go_url` =
`GO_API_BASE`, default `https://go.panelalpha.com`; contract in panelalpha-go `docs/operating-go/catalog-api.md`). The
panel never has its own Go credentials: it asks the Hub for a short-lived token, by its install id (`app_id`, §11).

`POST {hub}/api/panel/v1/go-token` (signed as §6 when paired, unsigned otherwise)

```json
{"app_id": "0f8fad5b-d9cb-469f-a165-70867728950e"}
```

The `app_id` is `Contracts\HubInstallation::appId()`, sent lower-case. The Hub answers
`{"token": "<EdDSA JWT>", "expires_at": "<ISO 8601>", "plan": "free|paid"}` (an hour). `HubClient::goToken()` sends it,
`Go\GoToken` keeps the token encrypted in the server cache until five minutes before `expires_at` and never hands it
to the browser, and `Go\GoCatalog` sends it as `Authorization: Bearer` to Go (10 s timeout, no redirects). A Go 401
drops the kept tokens and retries once with a new one.

`GoToken` asks in this order:

1. **Paired**: the signed `go-token`; the Hub gives the pairing's plan. A `401` forgets the pairing, as the report
   does, and is "not connected". A `404` (a Hub without `go-token`) asks the signed `/credential` below
   instead. Kept under `hub:go-token:` + the server id's SHA-256, whichever call gave it.
2. **Not paired, with a licence key** (`HubPanel::licenseKey()` set; Pro, Business and Multi; Community has none, so
   an unpaired Community panel never calls the Hub): the unsigned `go-token`, with the `app_id` only, never the key.
   The Hub gives a paid token only when its licence server knows a valid paid licence for that `app_id` on the calling
   IP; it limits the call to 10 a minute per IP and per `app_id`. Kept under `hub:go-token:app:` + the SHA-256 of the
   `app_id` and the key. The answers:
   - `200`: the token.
   - `403` (no paid licence for this install on this IP; a free panel has to pair): "not connected"; the refusal is
     remembered for 10 minutes, so the panel does not ask again before then.
   - `404` (a Hub without `go-token`): the unsigned `/license-credential` below, with the key; while its token is
     kept, `go-token` is not asked.
   - `429` (the Hub's limit), `503` (the licence server not answering and no paid answer for this install in the last
     24 hours, or Go not configured on the Hub), any other status or no answer: "catalog unavailable", asked again
     on the next request.

3. **Not paired, no licence key, a paid licence bound to the install id** (licensing v2: the licence server knows the
   panel by its `app_id` and the panel stores no key; `Contracts\HubLicensedInstall::hasPaidLicence()`, read from the
   panel's stored licence, never the licence server; 2026-12-06, admin-area-controller#5: a licensed Multi panel,
   which cannot pair, was "not connected"): the same unsigned `go-token` with the `app_id`, the same answers as in 2.,
   kept under `hub:go-token:app:` + the SHA-256 of the `app_id` and an empty key. A `404` (a Hub without `go-token`)
   is "catalog unavailable": there is no key for `/license-credential`.
4. **Neither**: "not connected", and nothing is asked.

Every call carries the `app_id`: every panel has one (made at the install, and on first read when the row is
missing), so one that cannot be read means the settings cannot, and the token is "catalog unavailable" without a call.
None of the unpaired calls, nor their refusals, ever forgets the pairing.

**Legacy: a Hub without `go-token`.** The signed call of a paired panel:

`POST {hub}/api/panel/v1/credential` (signed as §6)

```json
{"purpose": "go"}
```

The Hub answers `{"token", "expires_at"}` (`sub` the account, `conn` this pairing, `plan` free or paid);
`HubClient::credential()` sends it. A Hub 401 forgets the pairing, as the report does; any other failure (or no answer)
is "catalog unavailable" and never breaks the onboarding.

The unsigned call of a panel that is not paired but has a licence key:

`POST {hub}/api/panel/v1/license-credential` (unsigned)

```json
{"purpose": "go", "license_key": "<the licence key, 16-128 characters>"}
```

The Hub gives a paid Go token when the licence is active, paid and bound to the calling IP; it limits the call to 10 a
minute per IP and per key. `HubClient::licenseCredential()` sends it. The answers:

- `200` `{"token", "expires_at"}`: kept under its own cache entry (`hub:go-token:lic:` + the key's SHA-256), until
  five minutes before `expires_at`.
- `403` (an unknown key, an unpaid licence or another IP alike): "not connected"; the refusal is remembered for 10
  minutes, and stops the unsigned `go-token` too for that time.
- `429`, `503`, any other status or no answer: "catalog unavailable", asked again on the next request.

Every product serves the catalog to the Client Area from this package at `/api/go{, /apps, /search, /categories,
/apps/{slug}}` (routes `go.status`, `go.apps`, `go.search`, `go.categories`, `go.app`; a signed-in Client Area user,
120 a minute per user). `GET /api/go` answers `{"connected", "available", "plan"?, "entitlements"?}`: `connected` is
false when the panel gets no token (not paired and no licence the Hub accepts), `available` whether Go answered with it.
The other routes answer 409 `hub_not_connected` when the panel gets no token and 503 `go_unavailable` when Go or the
Hub is down, Go's 404 and 429 passed on. `/home` `app.go_catalog` says, without calling the Hub or Go, whether the panel
is paired or has a licence key. An app is installed through the usual git onboarding (`POST /projects/deploy`) with the
`install.git_repo` and `install.git_branch` of `/apps/{slug}`, read when the app's details open.

## 11. Upgrade link (2026-11-16, Community)

"Upgrade Now" in the panel sends the browser to the Hub's order page. The plan choice, the payment (Stripe) and the paid
version's install command all live on the Hub; the panel only asks for the order URL. Community's
`POST /api/community/upgrade/start` (signed in, 5 a minute per user) makes the call and answers `{url}`; the browser then
opens that URL.

```
POST /api/panel/v1/upgrade-links
{"app_id":"0f8fad5b-d9cb-469f-a165-70867728950e","product":"single-server-community",
 "return_url":"https://panel.example.com"}
```

- `app_id` is the panel's own install id: a UUID v4 the panel makes once, at the install (an existing panel at its
  update; the host migration `…_generate_panel_app_id`, in every edition), and keeps in its `settings` table. It does
  not change while the panel lives. The Hub binds the order, and later the paid licence, to it. Since 2026-11-26 the
  connect request, the install-code claim and the report send it too (§2, §5a, §6).
- Unsigned: the panel need not be paired.
- `return_url` is the panel's own origin, for the order page's "Back to panel" link. The Hub does not append anything
  the panel must read; the panel has no return page.
- `200`/`201` `{"url":"https://{hub}/upgrade#<token>"}`: the order URL, with a single-use token (10 minutes) in its
  fragment so it never reaches a server log; the panel passes it on unchanged. A `url` outside `{hub}` is refused
  (502), as `link` in §2.
- `429` → 429; another status → 422 with the Hub's `message`; no network → 502.

## 12. PanelAlpha AI key (2026-11-25; Community, Pro and Business)

The AI Console (`panelalpha/ai-console`) offers a free model, "PanelAlpha AI", to a paired panel. The Hub owns everything
about money: it alone holds the LiteLLM master key and the OpenRouter key, decides who gets a key and with which limits
(from the account, its plan, `product` and `license_key`), and the panel hard-codes no amount. The key is a LiteLLM
virtual key; the panel sends it with laravel/ai's OpenAI-compatible driver to the `base_url` the Hub names and never talks
to LiteLLM's admin API. The Hub-side design (LiteLLM teams, keys, model aliases, abuse rules) is
`panelalpha-ai-hub-brief.md` next to this file.

`POST {hub}/api/panel/v1/ai-key` (signed as §6)

```json
{"rotate": false}
```

**The Hub rotates the key every 30 minutes.** Each key lives 60 minutes (LiteLLM `duration`), and a new one is issued
once the current one is 30 minutes old. A key thus outlives its refresh time by 30 minutes, the longest a console turn
runs (the long worker's 1800 s), so a turn that starts with a key finishes with it. With `rotate: false` the Hub answers
the pairing's current key while it is younger than 30 minutes, else (or when there is none, or LiteLLM no longer knows
it) generates the next one; within one rotation window the call is idempotent. `rotate: true` asks for a new key now:
the panel sends it after the gateway refused the stored one (401); the Hub then deletes the old key.

`200`:

```json
{
  "key": "sk-…",
  "refresh_at": "2026-11-25T12:30:00Z",
  "expires_at": "2026-11-25T13:00:00Z",
  "base_url": "https://ai.panelalpha.com/v1",
  "models": [
    {"id": "panelalpha-default", "name": "PanelAlpha Default", "context_length": 131072, "vision": true},
    {"id": "panelalpha-fast", "name": "PanelAlpha Fast", "context_length": 131072, "vision": false}
  ],
  "default_model": "panelalpha-default",
  "compaction_model": "panelalpha-fast",
  "plan": "free",
  "limits": {
    "budget_usd": 2.0, "period": "month", "resets_at": "2026-12-01T00:00:00Z",
    "rpm": 20, "max_output_tokens": 4096, "max_steps": 40
  }
}
```

- `key` (required): the LiteLLM virtual key of this pairing. `base_url` (required): the LiteLLM proxy's OpenAI-compatible
  root, `https` only (no credentials, query or fragment); anything else is refused as "no usable key".
- `refresh_at`, `expires_at`: when the panel asks for the next key, and when LiteLLM stops taking this one. The panel
  asks again once `refresh_at` has passed (before a turn is queued and when the worker starts it), keeps a due key
  while the Hub does not answer, and never sends one past `expires_at`. Without `refresh_at` it refreshes 30 minutes
  before `expires_at`; without both, once a day.
- `models` (at least one): the LiteLLM model aliases the key may call, each with its `context_length` (the console's
  compaction window) and `vision` (it reads `panel_site_preview` screenshots). Every model must support tool calling.
  `default_model` must be one of them (else the first is used); `compaction_model` (optional, one of them) summarises
  long conversations.
- `plan`: `free` or `paid`. On `free` the panel's limit message offers the upgrade.
- `limits`: all optional. `budget_usd`, `period`, `resets_at` and `rpm` are shown to the user; `max_output_tokens` caps
  one request's answer (`max_tokens`, default 4096) and `max_steps` the model requests of one agent turn (default 40,
  the console's own default is 100). The operator's lower `AI_CONSOLE_MAX_TOKENS` / `AI_CONSOLE_MAX_STEPS` win.

Errors: `401` → the pairing is forgotten (as the report). `403` `{"error":"not_eligible","message":"…"}`: the account
gets no key; the panel shows `message` as it is (e.g. "Verify your PanelAlpha email address first."). `429` → the
panel's 429. Anything else (or no answer) → "PanelAlpha could not answer", 503.

`POST {hub}/api/panel/v1/ai-key/usage` (signed as §6, body `[]`) → `200 {"spent_usd": 0.42, "budget_usd": 2.0,
"resets_at": "2026-12-01T00:00:00Z"}` (the budget's spend, from LiteLLM `/team/info`; `budget_usd` null when there is
none). The same errors.

**The panel side.** `PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi` (through `HubClient::aiKey()` and
`aiKeyUsage()`):

- Settings → AI Console offers "PanelAlpha AI (free)" first wherever the product binds the Hub package, with a hint to
  connect while the panel is not paired: the Client Area's in Community, the Admin Area's in Pro and Business (both
  through `Support\ConsoleConfiguration`); Multi has no Hub integration and does not offer it. On a multi-user panel
  every client's turns use the pairing's one key. Choosing it
  (`PUT /api/ai-console/settings` or `PUT /api/admin/settings/ai-console`, `{driver: "panelalpha", accept_terms: true,
  model?}`) needs the terms accepted once (`ai-console-panelalpha-terms` = the terms version: the
  prompts, tool results and screenshots pass through PanelAlpha and OpenRouter to the model's provider), then fetches
  the key. Not paired → 409 `hub_not_connected`; terms not accepted → 409 `terms_not_accepted`; the Hub's 403 → 403
  `not_eligible` with its message; a model the Hub does not offer → 422. The own provider's URL and key stay stored.
- The answer is stored encrypted at rest (`ai-console-panelalpha-key`) with the SHA-256 of the pairing's `server_id`.
  Once the panel is disconnected (§9), forgotten after a 401 or paired with another server, the stored key is deleted
  on its next read and never sent. It never reaches the browser; the page sees `has_key`, the models and the limits.
- It is asked for again past `refresh_at` (the 30-minute rotation), after `limits.resets_at` and at least once a day
  (a Hub that does not answer leaves the stored key in use until `expires_at`), and with `rotate: true` after the
  gateway refused it.
- A turn's LiteLLM `budget_exceeded` (HTTP 400, `error.type`) reads "The free PanelAlpha AI limit for this period is used
  up. It renews on <resets_at>." plus the upgrade (plan `free`) or the own provider; a 429 names `limits.rpm`. The turn
  carries `error_code: panelalpha_ai_limit_reached` and, where the upgrade is offered (Community on plan `free`, no demo),
  `upgrade: true`: the Client Area opens its Upgrade (§11) from there.
- `GET /api/ai-console/panelalpha/usage` (Community's user, 30 a minute) and `GET
  /api/admin/settings/ai-console/panelalpha/usage` (an administrator who may view the settings) serve the usage, kept
  a minute. A client of a multi-user panel never sees it.
- A demo panel pairs with no Hub and makes none of these calls: choosing PanelAlpha AI, its models and its usage
  answer 403 "Not available in the demo.", and a stored key is not sent.
