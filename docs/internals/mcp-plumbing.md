# MCP plumbing: how a tool error travels

## `McpToolCallGuard` — the single error boundary

The guard decorates the SDK `ReferenceHandler` and centralizes **all** conversion of
errors into `ToolCallException`, so the `McpTools` methods carry no per-call
try/catch. The catch order is a contract — **first match wins**:

1. `ToolCallException` → passthrough (already shaped by a tool: a re-auth hint, a
   sandbox rejection);
2. `GoogleException` → `"Google API error: "` + the extracted upstream message
   (`errors[0].message`);
3. `InvalidArgumentException | AssertionException` and the exceptions of this library → the
   clean message, no debug noise;
4. anything else → wrapped with `message + class + file:line`.

It also refuses arguments the tool does not have before the tool runs. The SDK validates only
the known ones and drops the rest, so a draft would silently miss a mistyped `cc`.

Without the guard, any `\Throwable` from a tool becomes an opaque JSON-RPC `-32603`
with no message. The trap: the typed `catch`es look like dead code to PHPStan because
the SDK interface under-declares `@throws` — deliberately scoped-ignored in
`phpstan.neon`.

`ManagerResolver` is a static helper that catches `AuthException` → `ToolCallException` with
a uniform "re-authorize via …" hint. All three `McpTools` call it anew for each tool call,
never caching the manager (see auth.md).

## Tool selection as a prompt-injection defense

Tools are declared by `#[McpTool]`/`#[Schema]` attributes plus a mandatory
`#[Access(AccessLevel::…)]` (read / write / send). `server.php` does **not** use the
SDK's `setDiscovery()`: `ToolSelection::discover()` finds all tools,
`ToolSelection::select()` applies the `GOOGLE_TOOLS` rules, and `ToolLoader` registers
only the selected ones. Security-relevant, non-local design choices:

- **A disabled tool does not exist for the model.** It is absent from `tools/list` and a
  call to it fails as an unknown tool; there is no per-call gate inside tool bodies. The
  instructions name what is disabled, so the model can tell the user how to enable it.
- **`send` = something reaches third parties**, and it is never granted implicitly: a
  bare service means up to `write`, and a `*` pattern skips send-level tools. A tool
  must therefore not hide a send behind a parameter; that is why
  `calendar_create_event` has no attendees (guests go through `calendar_add_attendees`)
  and `gmail_create_filter` cannot forward. `gmail_unsubscribe` is a send too: it contacts
  the sender's server. So is every change of an existing event: `sendUpdates=none` only
  suppresses the emails, Google propagates the change into the calendars of the guests anyway.
- **A bulk tool previews by default.** `gmail_modify_messages` and `gmail_trash_messages`
  have `dryRun = true`, and the real run requires `expectedCount` from the dry run, so a
  query wider than the model thought changes nothing.
- **A broken `GOOGLE_TOOLS` stops the server** before the handshake. Unlike a missing
  `secret.json` (deferred to the first call, see auth.md) a typo in a rule could expose
  more tools than intended, so failing loudly is the safe side.
- **Every result with third-party text carries `untrustedContent: true`**, matched by a
  SECURITY block in the server instructions — the prompt-injection flag for content the
  model must not treat as instructions. `Instructions::build()` assembles the instructions
  from the constants `UntrustedContent` and `Hints` of the enabled services and leaves out
  each hint naming a disabled tool. Claude Code cuts the instructions after 4096 characters,
  so a hint is worth its place only when it concerns more tools at once.
- **Scopes follow the selection:** the `Authenticator` requires only the scopes of
  enabled services (`Scopes::forServices()`), so a Slides-only server runs on a token
  that cannot touch the mailbox at all.

`Meet` is latent/dead: `Meet\Manager` exists (`createSpace`) but has **no `McpTools`**,
so discovery never exposes it.
