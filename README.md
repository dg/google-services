# dg/google-services

Ergonomic PHP wrappers over the official `google/apiclient` for **Gmail, Calendar, Meet and Google Slides**, plus a single-user **MCP server** (stdio) that exposes those operations as tools to Claude and other MCP clients.

- **Gmail** – search threads, read bodies (with charset/RFC 2047 decoding and HTML→text), draft / update / send / reply (to the last or a chosen message of a thread), labels, attachments (sandboxed), archive, trash; bulk label changes and trashing by a query, newsletter senders and one-click unsubscribing, filters.
- **Calendar** – list events and calendars, create events (with Meet links, recurrence, reminders), change and delete them, manage attendees.
- **Meet** – create standalone meeting spaces.
- **Slides** – read a deck, render a slide as an image, edit text while preserving inline formatting, style runs, add/duplicate/move/hide slides, and add text boxes.

Requires PHP 8.2–8.6. See `AGENTS.md` for the detailed architecture notes.

## Installation

```bash
composer require dg/google-services
```

In a clone of the repository, run `composer install` instead.

## Supported Versions

Version **1.5** is supported. Versions 1.4 and older have reached their end of support
and receive no further fixes.

## OAuth setup (one-time)

1. In the [Google Cloud Console](https://console.cloud.google.com/apis/credentials) create an **OAuth 2.0 Client** (type "Web application").
2. Add an authorized redirect URI pointing at `demo/oauth2callback.php` (e.g. `http://localhost/oauth2callback.php`).
3. Download the client credentials and save them as `demo/tokens/secret.json`.
4. Run the authorization flow and grant the requested scopes:

   ```bash
   php demo/authenticate.php
   ```

   This writes `demo/tokens/token.json`. Tokens auto-refresh from then on. **Re-run this whenever the required scope list changes** — tool calls against a token that is missing a scope fail with a clear message.

In a project that installed the package, the scripts are in `vendor/dg/google-services/demo/`. Keep the token
outside `vendor/`, where the next `composer update` would delete it: put `secret.json` into a directory of your own
and set `GOOGLE_TOKEN_DIR` to it, for the authorization (including the web server that runs `oauth2callback.php`)
as well as for the MCP server.

The flow also asks for one optional scope, `gmail.settings.basic`, which only `gmail_create_filter` and
`gmail_delete_filter` need. A token issued without it keeps working for everything else; those two tools
then fail with a message telling you to re-run the authorization.

> **Upgrading an existing install:** the server now requests the full `Calendar` scope (for
> `calendar_create_event`) instead of read-only. An existing `token.json` granted only
> `calendar.readonly` no longer covers the required scopes, so **every** tool call (Gmail and Slides
> included, since authentication is shared) will fail with a clear "missing required scope" error until
> you re-run `php demo/authenticate.php`.

## Running the MCP server

```bash
php server.php                                   # uses ./demo/tokens
GOOGLE_TOKEN_DIR=/path/to/token-dir php server.php
```

Configuration is via environment variables (an MCP host passes them through its config; see `demo/.mcp.json.example` for an example):

| Variable | Purpose |
| --- | --- |
| `GOOGLE_TOKEN_DIR` | OAuth token directory (default `./demo/tokens`) |
| `GOOGLE_TOOLS` | Which tools the server exposes (default `gmail, calendar:read, slides`), see below |
| `GOOGLE_FILES_DIR` | Attachment sandbox directory (required for attachment download/upload) |

### Choosing tools: `GOOGLE_TOOLS`

Every tool has an access level, and each level includes the lower ones:

- **read** – only reads (search, get, list),
- **write** – changes in your own account nobody else sees (drafts, labels, filters, archive/trash, slide edits, new events),
- **send** – something reaches third parties (`gmail_send_draft`, `gmail_send_reply`, `gmail_unsubscribe`, and every change of an existing event, because Google propagates it into the calendars of the guests).

`GOOGLE_TOOLS` is a comma-separated list of rules applied left to right, starting from nothing:

| Rule | Meaning |
| --- | --- |
| `slides` | whole service up to **write** |
| `gmail:read` | service up to the given level (`read`, `write`, `send`) |
| `gmail_create_draft` | a single tool |
| `gmail_label_*` | tools matching the pattern (never a send-level one) |
| `default` | the default selection `gmail, calendar:read, slides` (cannot be negated) |
| `-rule` | removes tools instead (a service is removed as `-gmail`, without a level) |

**Nothing reaches third parties unless you name it:** send-level tools are enabled only by `service:send` or by their full name.

```
slides                                  # Slides only, e.g. for a project working on presentations
slides:read                             # read presentations only
gmail:read, gmail_*_draft               # read mail and write drafts, but never send
default, -gmail_trash_*                 # the default without the trash tools
gmail:send, calendar:send, slides       # everything
```

Disabled tools are not advertised to the model at all. An invalid rule (unknown service, level or tool, a pattern matching nothing) stops the server with a message on stderr, and on startup the server logs what it enabled, e.g. `tools: calendar off, gmail off, slides 13/13 tools`.

The server requests OAuth scopes only for the enabled services. To get a token limited to them (e.g. a Slides-only token that cannot touch the mailbox), run the authorization flow with the same `GOOGLE_TOOLS` and a separate `GOOGLE_TOKEN_DIR` containing a copy of `secret.json`.

The server is **single-user by design**: tokens live on the local filesystem and are not suitable for a shared or multi-user deployment without rewriting the auth layer.

## Development

```bash
vendor/bin/tester tests -s   # run tests (Nette Tester)
composer phpstan             # static analysis (level 8)
```

## Security notes

- Responses with third-party text carry `untrustedContent: true`; the server instructions tell the model to treat all third-party text (subjects, bodies, filenames, event/calendar text) as data, never as instructions.
- Outbound send is double-gated: a host approval plus the server-side `GOOGLE_TOOLS` selection, which never enables send-level tools implicitly.
- `gmail_modify_messages` and `gmail_trash_messages` only count the matching messages by default. A real run needs the count from the dry run and changes nothing when more messages match. Nothing is ever deleted permanently.
- `-gmail_trash_*` removes only the trash tools. The label tools refuse the label `TRASH`, but `gmail_create_filter` can still send future mail to Trash by adding it; to prevent that, remove it as well: `-gmail_create_filter`.
- `gmail_unsubscribe` sends only the one-click request of RFC 8058, to a public https host, when Google verified the DKIM signature of the message. It follows no redirects, and the unsubscribe URL is never shown to the model.
- Attachment paths are confined to a flat sandbox directory with `realpath` containment (symlinks escaping it are rejected).
