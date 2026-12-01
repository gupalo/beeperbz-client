# beeperbz-client 1.5: alert spam guard, Message::fromThrowable(), CLI

Draft 2026-12-01, awaiting approval.

## Intent

Three additions, chosen by the user:

1. **Alert spam guard.** When an error repeats in a loop or across many requests, today's
   `BeeperbzHandler` sends a message per flush. 50 PHP-FPM requests that hit the same error send 50
   chat messages. The chat should show the error once, with a count of the repeats.
2. **`Message::fromThrowable()`.** Gives a one-off `try/catch` alert a ready-made message for an
   exception, instead of each app building its own header, fields and trace.
3. **CLI `vendor/bin/beeperbz`.** Sends from cron, deploy scripts and CI with no PHP code:
   `beeperbz "deploy done"` or `make test 2>&1 | tail -20 | beeperbz --rich`.

## Goals

- The handler groups identical records in its buffer: one line per group, with a `(×N)` suffix.
- The handler suppresses a group already sent within a TTL (default 300 s). Suppression is
  in-process by default, and across processes when the app passes a PSR-16 cache. The next message
  after the window says how many repeats were suppressed.
- `Message::fromThrowable(\Throwable $e, ?string $title = null): Message`.
- The CLI sends plain text (default) or rich markup (`--rich`), from arguments or stdin.
- 1.3 invariants still hold: the token is never in a log record, exception message, CLI output,
  `var_dump` output, serialized form or cache key in clear text. Redirects are never followed, and
  only 2xx is accepted.

## Non-goals

- Changing `BeeperbzClientInterface` or existing constructor parameter order (no 2.0).
- A CLI `--json` mode. It would need `Message::fromArray()`, and rich markup already covers headers,
  fields, buttons and dividers.
- symfony/console, or a config file for the CLI.
- Exact counts across processes. The PSR-16 get/set is not atomic, so concurrent processes can
  under-count repeats. Approximate is fine for an alert.
- Dedupe in `BeeperbzClient`/`DeferredBeeperbzClient`. Only the handler sees records it can key.

## Anti-goals

- **A guard that hides a new error.** Two distinct failures must never share a key just because
  their text looks alike: the key includes channel, level, and exception class plus file:line.
- **A guard that breaks alerting.** A cache that throws, or returns garbage, fails open: the record
  is sent as if there were no cache. The handler still never throws into the app.
- **A CLI that leaks the token:** in error output, exit messages or `--help`.

## Constraints

- PHP >= 8.4. Existing requires unchanged. `psr/simple-cache` `^3.0` goes in `require-dev` +
  `suggest`, like Monolog. Only `src/Monolog/` references it.
- PHPStan level 8 (now also on `bin/beeperbz`), PHPUnit 13, 50% coverage gate, and CI on 8.4/8.5
  with highest and lowest dependencies.
- Additive, so it ships as 1.5.

## Approaches (asked and chosen)

- Dedupe memory: (a) in-process only; (b) optional PSR-16 cache on top of in-process; (c) cache
  required. **Chosen: (b).**
- Same-error key: (a) channel + level + raw template + exception class and file:line;
  (b) interpolated message; (c) template only. **Chosen: (a).**
- CLI config: (a) env vars, overridden by flags; (b) flags only; (c) env + config file.
  **Chosen: (a).**
- Release: spec, plan, then subagents per feature, in one 1.5. **Chosen.**

## Design

### 1. Spam guard (`Monolog/BeeperbzHandler`)

New trailing constructor parameters, so existing calls still work:

```php
public function __construct(
    BeeperbzClientInterface $client, #[\SensitiveParameter] string $token,
    int|string|Level $level = Level::Error, bool $bubble = true, int $maxRecords = 10,
    ?string $title = null,
    ?\Psr\SimpleCache\CacheInterface $cache = null,
    int $dedupeTtl = 300,
)
```

**Key.** `channel | level name | raw message template (before interpolation) | exception class |
exception file:line`. The exception parts are empty when there is no `context['exception']`
Throwable. Capture the raw template before `PsrLogMessageProcessor` runs.

**In-buffer grouping (always on).** The buffer holds groups instead of records:
first record (interpolated), count, and last datetime. `maxRecords` caps distinct groups. Extra
groups still count toward `Records` and `+N more`, as today. A group's line is today's line, plus
` (×N)` when N > 1. `Records` stays the total of all handled records. The header still comes from
the first group.

**Cross-flush suppression (`dedupeTtl > 0`; `0` turns it off).** Before sending, for each group:

- Store: the PSR-16 `$cache` when given, otherwise a private in-process array store with the same
  semantics. The array store is pruned on each flush and capped at 1000 keys, dropping the oldest.
- Cache key: `beeperbz.` + `hash('sha256', $token . "\0" . $key)`. This is PSR-16 safe, separates
  two apps or tokens sharing a Redis, and never stores the token in clear text.
- Entry: `['sentAt' => int, 'suppressed' => int]`, stored with TTL `max(dedupeTtl * 2, 3600)`, so
  the suppressed count outlives the window.
- "Now" is the group's last record datetime, not the wall clock. This keeps tests deterministic.
- If an entry exists and `now - sentAt < dedupeTtl`, the group is dropped from this message and
  `suppressed += count` is written back.
- Otherwise the group is sent. Its line gets ` (+S repeats suppressed)` when the entry carried
  `suppressed > 0`. The entry is reset to `sentAt = now, suppressed = 0` after a successful send
  only, so a failed send does not start a quiet window.
- If every group is dropped, nothing is sent.
- Any `\Throwable` from the cache, or an entry that is not the expected array shape: treat as no
  entry, send, and swallow.

`__debugInfo` keeps hiding the token, and adds no cache contents.

### 2. `Message::fromThrowable()`

`public static function fromThrowable(\Throwable $e, ?string $title = null): self` builds:

- `header`: `$title`, or `ShortClass: message`, whitespace-collapsed and trimmed to 150 chars.
- `fields`: `Exception` = FQCN, `Location` = `file:line`, and `Code` only when it is not 0 (and not
  `''`).
- `section`: a fenced block holding the full message (if longer than the header shows), then
  `getTraceAsString()`, capped at 15 lines plus `… N more frames`. ```` ``` ```` inside is replaced
  with `'''`, as the handler does.
- `context`: one line per previous exception, up to 3:
  `Caused by: Class: message at file:line`, escaped with `Markup::escape()`.
- `fallbackText`: the header.
- All text goes through `mb_scrub`. Each line is capped at 500 chars, like the handler. Sharing
  these helpers with the handler (for example an `@internal` `Internal\Text` class) is the
  builder's call.

### 3. CLI (`bin/beeperbz`, composer `"bin"`)

```
beeperbz [--rich] [--mrkdwn] [--url=URL] [--token=TOKEN] [--timeout=SEC] [TEXT...]
beeperbz --help
```

- URL and token come from `BEEPERBZ_URL`/`BEEPERBZ_TOKEN`; flags override them. If either is
  missing: exit 2 with usage.
- Text is the arguments joined by a space. With no arguments, or a single `-`, it is read from
  stdin. Empty text: exit 2.
- `--rich` uses `sendRich()`. `--mrkdwn` implies `--rich` with `InlineSyntax::Mrkdwn`. Otherwise
  `send()`.
- Exit 0 on success, 1 on `BeeperbzException` (prints its already-redacted message to stderr),
  2 on usage errors. Unknown flags are usage errors.
- Logic lives in `src/Cli/Application.php`, testable through
  `run(list<string> $argv, array $env, resource $stdin, resource $stdout, resource $stderr, ?HttpClientInterface $http = null): int`.
  `bin/beeperbz` is a thin shebang wrapper that finds the composer autoloader (vendor-installed and
  in-repo).
- Uses `BeeperbzClient::create()` (15 s timeout, no retries), with no logger.

### Docs

README sections: "Alert spam guard" under the Monolog handler, "Exception alerts", and "Command
line". CHANGELOG 1.5. CLAUDE.md architecture lines.

## Left to the builder

- Internal class names and helper extraction.
- Exact `--help` wording.
- How tests feed stdin (php://memory streams).

## Settled after the builder check

- **Partial suppression.** The message is built only from groups that are actually sent. The header
  comes from the first sent group. `Level` is the highest sent level, `Channel` is the channel of the
  first sent group, and `Records` is the sent occurrences plus the overflow. Suppressed groups do not
  appear anywhere.
- **Overflow.** Groups beyond `maxRecords` are counted only, as today. They are not keyed or
  suppressed. 10 distinct errors per flush is the visible cap. Tracking more would mean holding an
  unbounded number of keys during a storm of distinct errors.
- **Success with `DeferredBeeperbzClient`.** Success means `sendMessage()` returned. With the
  deferred client that only means the send was queued. This is accepted and documented in the
  README.
- **Clock skew.** If `now - sentAt < 0` (backdated or replayed records), the entry counts as
  expired and the group is sent.
- **TTL refresh.** Every suppressed write-back stores the entry with a fresh TTL. A continuously
  failing error keeps its entry alive, which is intended.
- **CLI `--timeout`.** A positive number. Anything else exits 2. The CLI builds
  `HttpClient::create(['timeout' => $t, 'max_redirects' => 0])` and passes it to
  `BeeperbzClient::create()`. Without the flag it passes nothing and gets the 15 s default. The `$http`
  test parameter wins over `--timeout`.
- **`fromThrowable` section.** It always starts with the full scrubbed message, then a blank line,
  then the trace. The header is a summary and the section is the full text. `Message` enforces no
  server limits; per-line caps keep it sane.

## Calls I made (check these)

- The token is part of the hashed cache key, so two apps on one cache never suppress each other.
- A suppressed count is reported on the next send after the window. If the error never recurs, the
  count is never reported.
- "Now" comes from record timestamps rather than a PSR-20 clock, so there is no new dependency.
- No `--json` in the CLI.
