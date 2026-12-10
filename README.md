# bcl/toolkit

The shared PHP layer under every one of my Laravel apps: Microsoft Entra SSO and
the domain allowlist, Passport/Sanctum token plumbing, the MCP `Tool` base with
instructions versioning, the org-agnostic brand registry (identity, theming and
per-brand mailers), capability tokens and TTL parsing, Filament panel glue, the
generic model capability traits, and the Pest contracts that keep consumers
honest. It is deliberately org-neutral — it ships an *empty* brand registry and
nothing that knows about a particular client; each app registers its own brands.
The point is that six apps speak one vocabulary, and a fix lands once.

## Install

The package isn't on Packagist. Add the VCS repository and pin a tagged release:

```json
{
    "require": {
        "bcl/toolkit": "^2.0"
    },
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/bullcitylearning/toolkit"
        }
    ]
}
```

```bash
composer require bcl/toolkit:^2.0 laravel/mcp:^1.4 -W
php artisan vendor:publish --tag=bcl-toolkit-config   # config/brands.php
```

The service provider is auto-discovered. Publishable tags: `bcl-toolkit-config`
(the brand registry) and `bcl-toolkit-views` (the Filament socialite buttons).

**Pin, don't track `dev-main`.** A pinned app adopts toolkit changes when
someone deliberately runs `composer update bcl/toolkit` and its own suite passes
— which is what lets one app take an improvement without four others changing
underneath it.

## Docs

| Doc | What's in it |
|---|---|
| [`docs/concerns.md`](docs/concerns.md) | The model capability traits — `LogsModelActivity` (activitylog defaults, secret and encrypted-cast exclusions), `HasMetaData` (the schemaless `metadata`/`md` escape hatch), `HasTranslations` (locale-correct `toArray()`). Setup, behavior, and how to override each. |

## MCP authorization

Since v1.3.0 the toolkit implements the **MCP authorization standard**
(`jims_dev_way/playbooks/new-laravel-app.md` step 5). The standard holds the
rules; this is the API:

- **`Bcl\Toolkit\Mcp\GatedTool`**: declare `capability()` (an ordinary Laravel
  ability such as `sends.approve`) and write `perform(Request $request, ...)`
  instead of `handle()`. The tool is hidden from callers without the ability
  and re-checked on every call. A refusal is `{"error":"forbidden","capability":"…"}`
  with `isError: true`, and an ability nobody defined is denied. Note that an
  app `Gate::before` that returns `true` for super-admins also allows undefined
  abilities. Plain `Tool` subclasses behave exactly as before.
- **Audit**: every gated call writes an activitylog row (`log_name` `mcp`,
  event `tool.called` or `tool.refused`, caused by the user). Its properties are
  server, tool, capability, `auth`/`client_id`/`token_id`, the protocol the
  client asked for (`protocol_era` `legacy|modern`, `protocol_version` from the
  `MCP-Protocol-Version` header or `_meta`; null for a 2025-03-26 client, which
  sends neither), outcome (`ok|error|forbidden`) and the arguments, with keys matching
  `pass|secret|token|key|credential|authorization|cookie` redacted.
- **`Mcp::bclWeb(AppServer::class, admin: AdminServer::class)`** adds
  `/mcp/admin` (`auth:api`, the `mcp:admin` scope, `throttle:mcp-admin` at
  30/min). Its OAuth discovery advertises `mcp:admin`, so a connector pointed at
  it asks for that scope. `php artisan bcl:mcp-token --scope=mcp:admin
  --path=/mcp/admin` mints an admin PAT. Without `admin:` the routes are
  unchanged.
- **`Bcl\Toolkit\Testing\AssertsMcpAuthorization`** (`uses(...)` in Pest) adds
  `assertToolHiddenFrom`, `assertToolVisibleTo`, `assertToolRefusedFor`,
  `assertToolAudited` and `assertEveryToolGated` (in-process), plus two that go
  through the app's real route, middleware and Passport guard (v2.0.0):
  - `assertGatedToolCallableOverHttp('/mcp', ApproveSendTool::class, $user, $args)`:
    a `tools/call` with a bearer token succeeds. It catches a capability that
    can't resolve under `auth:api` (a `User` without `$guard_name = 'web'`).
  - `assertMcpServesBothEras('/mcp', SomeTool::class, $user, $args)`: legacy
    `initialize` at 2025-06-18 and 2025-11-25, then `tools/list` (every page:
    laravel/mcp pages it at 15, and since v2.0.1 the assertion follows
    `nextCursor`) and `tools/call`; modern `server/discover`, `tools/list` and `tools/call` at
    2026-07-28 with `_meta` and the mirrored headers; `Origin: https://claude.ai`
    accepted and a foreign origin refused. Every app adds one of these against
    its real `/mcp` and one of its tools.

  Both mint a Passport personal access token the way `bcl:mcp-token` does
  (`mcp:use`, or `mcp:admin` for `/mcp/admin`). If the test app has no
  personal access client or key pair, they create one, so a suite needs no
  Passport setup of its own. The user model needs the toolkit's `HasApiTokens`
  (or Passport's).

How it hooks laravel/mcp: `tools/call` looks tools up through the same
`shouldRegister()` filter as `tools/list`, so the toolkit binds its own
`CallTool` subclass. While a call to a gated tool is in flight, that tool stays
resolvable, and its final `handle()` does the refusing and auditing. It doesn't
change how any other tool is dispatched. laravel/mcp 1.x still resolves both
methods through one filter (`ServerContext::tools()`, `eligibleForRegistration()`)
and offers no supported seam for a refusal, so the override stays;
`tests/Feature/GatedToolTest.php` fails if the binding stops taking effect.

## MCP protocol (v2.0.0)

v2.0.0 requires **laravel/mcp ^1.4** (v1.x before it required ^0.9). laravel/mcp
1.x serves MCP revision **2026-07-28**: stateless, `server/discover` instead of
`initialize`, the protocol version and client capabilities in every request's
`params._meta`, and the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name`
headers validated against the body (a mismatch is HTTP 400, JSON-RPC `-32020`).
It still answers the legacy `initialize` handshake at 2025-03-26, 2025-06-18
and 2025-11-25 (2024-11-05 is offered 2025-11-25), and serves those clients
without `_meta` or the headers. That is how claude.ai connectors and Claude Code
talk today, so both eras stay served until the audit's `protocol_era` shows
nobody uses the old one. Read laravel/mcp's `UPGRADE.md` before moving an
app: session ids, the `SessionInitialized` event and `Server::CAPABILITY_UI` are
gone, and some error codes changed.

**Origin.** Since laravel/mcp 1.2 every `Mcp::web()` route runs
`ValidateOrigin` ahead of authentication. A request without an `Origin` header
passes (Claude Code, SDKs, server-side connectors), as do loopback and the
app's own `APP_URL`; any other origin gets a 403. The toolkit adds exactly one
default, `https://claude.ai` (`ToolkitServiceProvider::MCP_ALLOWED_ORIGINS`),
written to `mcp.allowed_origins` only when the app hasn't set that key. An app
that sets it replaces the list.

**Tests that post to `/mcp` themselves** must speak one era or the other. A
legacy-style message (no `_meta`) needs nothing extra. A modern one needs
`_meta` and the mirrored headers, as in `UPGRADE.md` or `McpProtocolTest`.

## Releases

Semver, tagged, `main` is the only branch:

- **patch** — fixes and docs; **minor** — new capability or a tightened default
  that doesn't change a documented API; **major** — anything a consumer must
  edit code for.
- Consumers pin `^2.0` (v2.0.0 moved laravel/mcp to 1.x) and upgrade one app
  at a time, tests as the gate.
- Security-relevant changes say so in the tag notes, so a consumer reading
  `git tag -n` knows which update is not optional.

## Working on it

```bash
composer test              # Pest (orchestra/testbench — no host app needed)
composer pint -- --test    # lint check; drop --test to fix
```

Both must be green before tagging. CI runs the same pair plus a blocking
`composer audit` on every push and weekly on a schedule; it deploys nothing.

New shared code arrives here by promotion — a pattern proves itself in an app,
then graduates rather than getting copy-pasted into app three. The rules for
what belongs here (and what belongs in `laravel_base` or a shared JS package)
live in `jims_dev_way/playbooks/shared-code.md`; the model-trait style lives in
`playbooks/model-composition.md`.
