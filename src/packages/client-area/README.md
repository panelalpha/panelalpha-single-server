# panelalpha/client-area

Edition-agnostic Client Area core: applications (Engine projects) as a given user sees them.

It defines three of the four edition contracts (`ApplicationRepository`, `AccessResolver`,
`ApplicationProvisioner`; `EngineResolver` is `panelalpha/engine-client`'s) and binds the Community answers (one user, one
Engine) as their defaults with `bindIf()` (`SingleOwnerApplicationRepository`, `SingleEngineResolver`,
`SingleUserAccessResolver`, `SingleEngineProvisioner`); a Pro/Multi edition package replaces them with `singleton()`.
Controllers, routes, sync, privileges and the Client Area's rendering of Engine failures live here and must work
unchanged in every edition; the Engine client itself is `panelalpha/engine-client` (`src/packages/engine-client`).

The user API, MCP at `<panel>/mcp` and REST with a key on the Client Area's own `<panel>/api` routes (keys from
`panelalpha/api-keys`), and MCP's OAuth (Laravel Passport as the
authorization server, `laravel/mcp`'s discovery and client registration, the consent page's API at
`/api/community/mcp-oauth/authorization`) are registered here for every edition. Every call is one of the panel's own
tools, checked against the signed-in user's projects and privileges, and the `UserApiPolicy` an edition binds decides
whether the user may use the API at all (the default, `CommunityOwnerApiPolicy`, allows the Community owner only). No
call is passed on to an Engine and no Engine token is minted for the user: [docs/user-api.md](docs/user-api.md).
