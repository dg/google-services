# Managers: the Manager pattern, Gmail MIME, Slides diff

A `Manager` wraps a `Google\Service\X`; the matching `McpTools` exposes operations as
MCP tools. There is one **construction-contract seam** worth knowing: `Gmail\Manager`
takes an already-built `Gmail` service (the factory builds it outside), while
`Calendar`/`Slides`/`Meet` managers take a `Google\Client` and build the service
**inside**. Two different contracts.

## Gmail: MIME and reply traps

- **`executeBatch` flips global state.** `setUseBatch(true)` toggles a flag on the shared
  `Client`, balanced by try/finally — explicitly **not safe when the Client is shared
  across concurrent requests** (Swoole/parallel). Listing (`searchThreads`/`listDrafts`)
  fetches only IDs, then batch-fetches metadata; a per-item error arrives as a
  `GoogleException` under the ID: a refusal by a rate limit is repeated (see below),
  any other is rethrown.
- **Encoding is hardened because the whole MCP response is `json_encode`d.**
  `decodeHeader` does RFC 2047 → UTF-8; `decodeTextPart` honors the declared charset
  (old ISO-8859-2/windows-1250 mail), falling back `mb_convert_encoding` →
  `iconv(...//IGNORE)` → `Strings::fixEncoding`, so a mislabeled charset can't produce a
  string that later breaks `json_encode`. Non-ASCII bytes that are valid UTF-8 are never
  converted: Exchange (Outlook) sends UTF-8 bodies labeled windows-1250 or ISO-8859-2.
  `splitAddressList` splits on commas **outside quotes**, and only then decodes the names:
  an encoded name may hold a comma (Outlook's `Surname, Name`) or a forged address, so
  `indexHeaders` leaves the address headers encoded.
- **`createReplyMessage` is the most delicate logic.** It answers the last message of the
  thread (skipping unsent drafts, which Gmail lists among them), or the one given by
  `$messageId` (the reply tools' `messageId`, needed when several people answered one BCC
  mass mail into a single thread); an ID from another thread is an
  `InvalidArgumentException`. Reply-To wins; otherwise, if that message is
  **ours** (sent from any of `getMyAddresses()`, aliases included), it addresses the
  original recipients (replying "to the sender" would just mail ourselves); our own
  addresses are stripped from Cc; `In-Reply-To`/`References` come from its message-id;
  `Re:` is added only if absent.
  `gmail_update_draft_reply` without `messageId` keeps the message the draft already
  answers: `findRepliedMessageId` matches the draft's `In-Reply-To` against the thread.
- **Attachment sandbox is two-layered.** The MCP layer's `resolveSandboxedPath` requires
  a flat filename, `realpath`-contains it, and checks for a symlink escape; the Manager
  layer enforces an 18 MB cap with a `filesize()` precheck **before** reading, so an
  oversize file can't be slurped into RAM first. Saved names are neutral, derived from
  **magic bytes** (`finfo`), never the client filename.

## Gmail: rate limits

Gmail refuses requests for two reasons: too many of one batch running at once, and a per-minute quota of the
user, which a long paged run exhausts. Both arrive as 429, or 403 with `rateLimitExceeded` /
`userRateLimitExceeded`, and both are waited out for longer than the one-minute window:

- **Single requests** (and the batch envelope) are repeated by the official client: `Authenticator::RetryConfig`
  sets its `retry` and `retry_map`. The map is narrower than the default one on purpose: the default repeats
  500 and 503 too, and such a request may have been carried out, so a repeated send could mail twice. A
  `Google\Client` built elsewhere has no such retry.
- **Items of a batch** are invisible to the client (the envelope is 200), so `collectBatch` repeats them. It stops
  at the first refused batch instead of sending the rest in vain, and any progress returns the pauses to the beginning.

## Gmail: bulk changes

- **Messages, not threads.** A thread operation would also take a human reply in the same conversation, and
  `batchModify` handles 1000 IDs per call at a fraction of the quota.
- **All IDs are listed before the first change**, because the change affects what the query matches and would
  shift the pages.
- **All or nothing.** `modifyMessages` requires the count from `previewMessages` and refuses when more messages
  match, or more than `MaxBulkMessages`; it never takes the first part silently. A failure between two calls of
  `batchModify` says how many messages were changed at least.
- **Trash is the label `TRASH`.** Permanent deletion (`batchDelete`) is left out; it would also need the scope
  `https://mail.google.com/`.

## Gmail: unsubscribing

`Unsubscriber` decides from `List-Unsubscribe`, `List-Unsubscribe-Post` and `Authentication-Results`, all of which
may be forged, so:

- Only the one-click POST of RFC 8058 is performed. Links and `mailto:` are left to the user.
- `dkim=pass` counts only from the **topmost** `Authentication-Results`, and only when it is by `mx.google.com`; a sender can put
  its own one lower. `indexHeaders` keeps the last header of a name, so it must not be used here.
- The whole URL is matched by one expression (https, default port, host name of public DNS), which leaves no room for
  the HTTP client to read a different host. The host must resolve to public addresses only and the connection is
  pinned to the checked one (`CURLOPT_RESOLVE`, no proxy), so a second DNS answer cannot redirect it inside the network.
- The URL carries a personal token: it never gets into a result or an exception, which is why the Guzzle exception
  is not even attached as the previous one.
- `listSubscriptions` reports the latest message that **offers** a way, not simply the latest: a shop sends receipts
  without the header from the same address as its newsletter.

## Slides: a UTF-16 diff engine

`Slides\Manager` carries a non-trivial, testable diff core worth its own attention:

- **`setShapeText` reconciles a mandatory trailing newline** — the API keeps exactly one
  trailing newline and refuses to delete it, so that is handled separately from the
  prefix/suffix `diffEdit`, to avoid **bold-bleed** (a single bold word just before the
  edit point would otherwise bleed bold to the end).
- **Indexing is UTF-16**, so a non-BMP character (emoji) counts as two units
  (`utf16Ranges`/`utf16Length`/`diffEdit`).
- **`decodeSoftBreaks`** maps `\v` → U+000B because the MCP transport drops a raw U+000B.
- **Optimistic locking** via `requiredRevisionId` → `WriteControl`. An edit whose ranges the
  manager computes from its own read requires the revision of that read by default.
- Empty placeholders/notes must **not** be filtered out or the "add a slide then fill it"
  workflow breaks.
- Field masks (`ContentFields`/`StyleFields`) request text-only, because the full DTO
  graph easily exceeds the MCP token budget.

Calendar (selective attendee notifications; IANA-vs-offset `eventDateTime`) and the dead
`Meet` are minor by comparison.
