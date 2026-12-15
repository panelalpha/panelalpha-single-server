# panelalpha/api-keys

API keys for a Laravel application's own routes: a Sanctum personal access token of any owner model, one gate in
front of every `api` route, and a policy per owner model for what the application adds. The panel's user keys
(Client Area) and administrator keys (Admin Area) are built on it.

## The key

`ApiKey` is Sanctum's `PersonalAccessToken` (`personal_access_tokens`, plain text `<id>|<secret>`) with two columns
the package adds (`database/migrations`):

- `revoked_at`: a revoked key is refused everywhere and kept, so its calls stay readable in the log;
- `allowed_ips`: the addresses and CIDR ranges the key works from (`IpAllowlist`), null for any. Whoever administers
  the keys sets it, apart from the abilities the key's owner chooses.

`ApiKeys` issues (`issue()`), finds (`find()`), revokes and changes keys.

## Abilities

`Abilities` is the one reader and writer of a key's abilities:

| Ability | Means |
| --- | --- |
| `api`, `mcp` | the surface the key works on: REST or MCP |
| `api:<METHOD /path>` | REST limited to these operations (`Operation::of()`: the route's method and path without the prefix) |
| `mcp:<tool>` | MCP limited to these tools |
| `project`, `project:<name>` | limited to these projects (`project` alone: none) |
| `*`, or no ability | everything |

No entry of a prefix is no limit. An empty limit is refused rather than stored, since it would read as none. Any other
entry is the application's own (`own()`, `entries()`, `withOwn()`) and survives every change.

## The gate

`ApiKeyGate` is pushed into the `api` middleware group. A request with no key, or with a key of an owner no policy is
registered for, goes on to the route's own `auth`. A key is checked in order: usable (401), `api`, its allowlist, the
route offered to keys (`KeyPolicy::reaches()`), its operation limit, its project limit (`KeyPolicy::projectOf()`,
`projectFree()`), then the policy's own refusal. Then the owner is signed in to the policy's guard for that request
only, with the key as its current access token. A call one route makes of another in process (`RouteCall`) is not
checked again.

On the MCP server's route (`KeyPolicy::isMcpDoor()`) the key is checked at the door only (usable, `mcp`, the
allowlist, the policy's refusal); each tool call is the server's to check.

## Using it

```php
// A service provider's boot():
app(KeyPolicies::class)->register(User::class, UserKeyPolicy::class);

// Issue a key: its plain text is shown once.
['key' => $key, 'plainText' => $plain] = app(ApiKeys::class)->issue(
    $user, 'CI', Abilities::build([Abilities::API], ['GET /projects']), expiresAt: null, allowedIps: ['203.0.113.0/24'],
);
```

A `KeyPolicy` names the guard, which routes keys may call, how a route names its project, the application's own
refusals (switches, plans, rate limits) and where each call is logged.
