# PanelAlpha AI: brief for the Hub team

The panel's AI Console gets a free model, "PanelAlpha AI", for panels paired with a PanelAlpha Hub account. The panel
side is built (`panelalpha/ai-console`); this brief is what the Hub has to build. The wire contract is
§12 of `hub-connect-contract.md`. The panel never changes the Hub and never talks to LiteLLM's admin API.

**Decided (2026-11-25):**

- The Hub owns money and eligibility. Only the Hub holds the LiteLLM master key and the OpenRouter key.
- One budget per Hub account, shared by all its panels. Each pairing gets its own key under that budget, so pairing
  more panels never multiplies the quota.
- The Hub team picks the amounts per plan and the models. The panel hard-codes neither: it shows what §12 answers.
- Keys are short-lived: the Hub rotates each pairing's key every 30 minutes (§2a).
- The console ships in every edition, Community included. On `plan: free` the panel offers the upgrade when the
  limit is reached.
- Community (single-user) chooses PanelAlpha AI in the Client Area's Settings → AI Console. Pro and Business (the
  single-server paid editions) choose it in the Admin Area's Settings → AI Console, where the administrator also turns
  the console on for the clients: every client's turns then use the one pairing's key and the account's budget. The Hub
  tells the products apart by the pairing's `product`, and may give the paid ones their own budget and `rpm`, or refuse
  one with `403 not_eligible`. Multi has no Hub integration and never asks for a key.
- A demo panel never asks for a key: it pairs with no Hub, and the panel refuses PanelAlpha AI there.

**Left to the Hub team:** the budget per plan (Free/Community, Pro, Multi), which OpenRouter models stand behind the
aliases, where LiteLLM runs, and any eligibility rule beyond "paired" (see *Abuse*).

## 1. Endpoints (Hub, signed as contract §6)

| Call | Does | Answers |
|---|---|---|
| `POST /api/panel/v1/ai-key` `{"rotate": bool}` | Find or create the account's team, then the pairing's key (below). With `rotate: true`, delete the pairing's key and create a new one. | `200` §12 body; `403 {"error":"not_eligible","message"}`; `401` unknown server; `429` |
| `POST /api/panel/v1/ai-key/usage` `[]` | `GET /team/info` for the account's team | `200 {"spent_usd","budget_usd","resets_at"}` |

- **Rotation:** with `rotate: false`, answer the stored key while it is younger than 30 minutes. Otherwise, or when
  there is none, or when `/key/info` says LiteLLM no longer knows it, generate the next key (§2a). Within one
  30-minute window the call is idempotent.
- **Store each pairing's key encrypted.** The Hub needs it to answer again. It also needs the LiteLLM `token` (the
  hashed id) to delete the key.
- **Rate-limit the endpoint** per server, e.g. 10 a minute. The panel calls it on first use, once a day, after the
  monthly reset and after a 401.
- **`message` on a 403** is shown to the panel user as it is. Write it for them, e.g. "PanelAlpha AI is not
  available for this account."

## 2. LiteLLM layout (open-source features only)

JWT auth and key regeneration are Enterprise features, so use virtual keys, teams and budgets. They are open source.

**Per Hub account: one team.** Create it on the account's first key:

```http
POST /team/new
Authorization: Bearer <LITELLM_MASTER_KEY>

{"team_alias": "hub-account-<account_id>",
 "max_budget": <plan budget USD>, "budget_duration": "1mo",
 "models": ["panelalpha-default", "panelalpha-fast"],
 "metadata": {"hub_account_id": "<account_id>", "plan": "free"}}
```

- Store `team_id` on the account.
- When the plan changes, call `POST /team/update {"team_id", "max_budget", "metadata.plan"}`.
- `budget_duration` resets `spend` and sets `budget_reset_at`. On an older LiteLLM without `1mo`, use `30d`.

**Per pairing: one key in that team.**

```http
POST /key/generate
{"team_id": "<team_id>", "key_alias": "hub-server-<server_id>",
 "models": ["panelalpha-default", "panelalpha-fast"],
 "rpm_limit": 20, "tpm_limit": 200000, "max_parallel_requests": 2,
 "metadata": {"hub_account_id": "<account_id>", "server_id": "<server_id>", "product": "<product>"}}
```

- The answer's `key` is what §12 sends. Its `token` is the id used to delete it.
- The key spends the team's budget. Give it no `max_budget` of its own unless you want a per-panel cap inside the
  account's budget.

**Expiry.** Generate every key with `"duration": "60m"`. LiteLLM then refuses it after an hour by itself, and the Hub
sends that time as `expires_at`.

**Delete a key** with `POST /key/delete {"keys": ["<token>"]}`. Do it on:

- `rotate: true` (then create a new key),
- the panel's disconnect (contract §9),
- a pairing the Hub revokes or forgets,
- account deletion (also `POST /team/delete {"team_ids": [...]}`).

**Read state** with:

- `GET /key/info?key=<token>`: is the key still known?
- `GET /team/info?team_id=<id>`: `team_info.spend`, `max_budget` and `budget_reset_at` → `spent_usd`, `budget_usd`
  and `resets_at` in the usage answer and in `limits.resets_at`.

**What the panel sees when a limit hits.** The panel matches these responses, so keep LiteLLM's defaults:

- A spent budget: `400 {"error":{"type":"budget_exceeded","message":"Budget has been exceeded! …"}}`.
- A rate limit: `429`.

## 2a. Rotation every 30 minutes

- **Each pairing has one current key.** Store its `issued_at` and `expires_at` (`issued_at + 60 min`) with it.
- **On `ai-key`:** if the current key is less than 30 minutes old, answer it with
  `refresh_at = issued_at + 30 min`. Otherwise generate the next key in the same team and make it current.
- **Leave the previous key to expire.** Do not delete it at rotation: a turn that started with it may still be
  running. Its remaining life is at least the 30 minutes a turn may take.
- **Clean up.** A periodic job deletes expired keys from LiteLLM with `/key/delete`. LiteLLM keeps the rows of
  expired keys otherwise.
- **Spend stays with the team.** The budget is on the team, so rotating keys never resets the account's spend.
- **The panel's side:**
  - It asks again once `refresh_at` has passed: before a turn is queued, and again when the worker starts it.
  - A stolen key works for an hour at most.
  - Revocation (disconnect, a revoked pairing) deletes all of the pairing's keys at once, the previous one too; `rotate: true` deletes the current one.
- **Load.** At most one `ai-key` call per active panel every 30 minutes. A panel that is not used makes none.

## 3. `config.yaml`

```yaml
model_list:
  - model_name: panelalpha-default        # tools + vision: the agent, panel_site_preview screenshots
    litellm_params:
      model: openrouter/<provider>/<model>
      api_key: os.environ/OPENROUTER_API_KEY
    model_info: {supports_function_calling: true, supports_vision: true}
  - model_name: panelalpha-fast           # tools, cheap: compaction and conversation titles
    litellm_params:
      model: openrouter/<provider>/<model>
      api_key: os.environ/OPENROUTER_API_KEY
    model_info: {supports_function_calling: true}

litellm_settings:
  max_budget: <global USD cap per period>  # proxy-wide hard stop, above all teams together
  budget_duration: 1mo
  drop_params: true

general_settings:
  master_key: os.environ/LITELLM_MASTER_KEY
  database_url: os.environ/DATABASE_URL    # Postgres: keys, teams and spend live here
  store_prompts_in_spend_logs: false       # spend logs keep cost and tokens, never the prompts
```

**Aliases.** Panels only ever see `panelalpha-*`. Swapping the OpenRouter model behind an alias needs no panel
release. §12 sends each alias's `context_length` and `vision`.

**Choosing the models.** Each must:

- support tool calling reliably over many steps,
- for `panelalpha-default`, also read images,
- have a context window of at least 64k.

It should also be among the cheapest that do. Check current OpenRouter prices and tool support when you choose.

**Hard caps.** Set all three:

1. the team budgets,
2. LiteLLM's global `max_budget`,
3. a credit limit on the OpenRouter key itself (OpenRouter → Keys). That limit still holds if LiteLLM is
   misconfigured.

**Privacy.**

- In the OpenRouter account's privacy settings, exclude providers that train on inputs.
- Prefer providers with zero data retention.
- The panel tells the user before first use that prompts pass through PanelAlpha and OpenRouter.

## 4. Hosting

- The panels reach only the proxy's OpenAI routes: `https://<host>/v1/chat/completions` and `/v1/models`, over a
  valid TLS certificate (the panel accepts only an https `base_url`).
- Keep the admin routes (`/key/*`, `/team/*`, `/ui`) and the master key on the Hub's private network.

## 5. Cost per turn

The console makes up to `max_steps` model requests per agent turn. Each request resends the conversation, which is
compacted at 75% of `context_length`. A rough worst case per turn is `max_steps × 0.75 × context_length` input tokens:

| `max_steps` | `context_length` | input tokens, worst case | at $0.10 / M | at $0.30 / M |
|---|---|---|---|---|
| 40 | 64k | ~1.9 M | ~$0.19 | ~$0.58 |
| 40 | 128k | ~3.8 M | ~$0.38 | ~$1.15 |
| 20 | 64k | ~1.0 M | ~$0.10 | ~$0.29 |

Typical turns are far below this: a few steps, plus provider prompt caching. Size `budget_usd`, `max_steps` and the
advertised `context_length` together. A smaller advertised window makes the panel compact earlier and spend less.
`max_output_tokens` caps each answer; the panel's default is 4096.

## 6. Abuse

- **Required:**
  - The budget is per account (the team), not per panel.
  - A Hub account can pair only so many panels; consider capping keys per team.
  - Delete keys on disconnect and on revocation.
- **Optional, the Hub team's call:**
  - a verified email before the first key,
  - a minimum account age,
  - a lower budget until the first paid order,
  - blocking accounts that create many pairings in a short time,
  - for paid plans, the paid budget only while `license_key` (from the report) is valid.

  Answer any refusal as `403 not_eligible` with a message the user can act on.
- **Watch** spend per team in LiteLLM's spend logs (cost only, no prompts), and alert on teams that hit the budget
  on day one.
