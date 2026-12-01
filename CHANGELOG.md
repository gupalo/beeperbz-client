# Changelog

All notable changes to this project will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.8] - 2026-12-01

### Changed
- Docs: dropped the 1.7 caveat that labels of buttons sent as rich markup reach the callback `label`
  with backslash escapes. The server now stores the plain label, the same text the clicker saw.
  Buttons on messages sent before that server fix keep their old labels.

## [1.7] - 2026-12-01

### Added
- Action buttons: `Button::ack()`, `Button::snooze(SnoozePeriod)`, `Button::reply()` (Slack only) and
  `Button::app($text, $payload)`, plus the `SnoozePeriod` enum. `Button::toMarkup()` gives the
  rich-markup form, with link URLs percent-encoded. An invalid `app:` payload throws
  `\InvalidArgumentException`.
- `Callback\CallbackVerifier` and `Callback\ActionCallback`: verify the HMAC-SHA256 signature and
  timestamp of an app action callback, parse its JSON body, and build the reply body. Failures throw
  `Callback\InvalidCallbackException`.
- Requires a beeperbz server with action-button support.

## [1.6] - 2026-12-01

### Fixed
- `Monolog\BeeperbzHandler` and `Message::fromThrowable()`: header and field text taken from logs or
  exceptions is escaped with `Markup::escape()`, so `*`, `_`, `[x](url)` and the like show as written.
  `$title` is still used as written, and the plain fallback text is unchanged.
- Long record lists and traces are split into several self-contained fenced sections of at most
  2 900 Slack characters, counting the `&`, `<` and `>` entities. Before, the server split one long
  section at a line break without knowing about fences, which broke the code block on Slack.
- `Message::fromThrowable()` caps the message at 20 lines (`… N more lines`).

## [1.5] - 2026-12-01

### Added
- `Monolog\BeeperbzHandler` spam guard: identical records (channel, level, message template,
  exception class and location) are grouped into one line with `(×N)`, and a group already sent
  within `$dedupeTtl` seconds (default 300, `0` disables) is suppressed and counted, reported as
  `(+S repeats suppressed)` on the next send. Optional PSR-16 `$cache` shares the window across
  processes (approximate counts); fails open. `psr/simple-cache` stays optional (`suggest`).
- `Message::fromThrowable(\Throwable, ?string $title = null)`: header, class/location/code fields,
  trace section and `Caused by` lines for an exception.
- `vendor/bin/beeperbz` command line: sends plain or rich text from arguments or stdin, configured by
  `BEEPERBZ_URL` / `BEEPERBZ_TOKEN` or flags. Exit 0 sent, 1 failed, 2 usage.

## [1.4] - 2026-11-30

### Added
- `Markup::escape()`: backslash-escapes all 32 ASCII punctuation characters so untrusted text shows as
  written in rich markup and `Message` texts (`InlineSyntax::Markdown`). Needs a beeperbz server with
  escape support.

## [1.3] - 2026-11-30

### Added
- `PendingSend` and `BeeperbzClient::sendAsync()`, `sendRichAsync()` and `sendMessageAsync()`: start a
  request and read the result later with `wait()`. An unwaited handle is checked and logged when it
  is destroyed.
  Argument errors are thrown by the `…Async()` call, not by `wait()`. A discarded handle waits at once
  in its destructor; there is no fire-and-forget.
- `DeferredBeeperbzClient`: queues sends and fires them together on `flush()`, which throws
  `Exception\DeferredSendException` (see `getFailures()`) after attempting every send. `reset()`
  (for `kernel.reset`) flushes the same way but never throws; the transport has already logged
  each failure. Concurrent sends may reach the chat out of order.
- `Monolog\BeeperbzHandler`: buffers records (default level `Error`, at most 10 per message) and sends
  one message per flush, close or reset. PSR-3 placeholders are interpolated, invalid UTF-8 is
  scrubbed and record lines are capped at 500 characters. Send failures are swallowed. Monolog stays
  optional (`suggest`).

### Security
- Tokens are kept as `\SensitiveParameterValue` inside the handler, the deferred queue and pending
  sends, and the response is hidden from stack-trace arguments, so no dump or trace shows the token.

## [1.2] - 2026-11-30

### Added
- `BeeperbzClient::create($baseUrl, ?$logger, ?$httpClient)`: one-line setup. The default HTTP client
  has a 15 s timeout (`BeeperbzClient::DEFAULT_TIMEOUT`), no retries and no logger of its own.
- Test doubles in `Gupalo\BeeperbzClient\Testing`: `NullBeeperbzClient` (sends nothing) and
  `InMemoryBeeperbzClient` (records calls as `SentMessage`, with `getSent()` and `reset()`).

## [1.1] - 2026-11-30

### Changed
- `HttpTransport` logs request failures (non-2xx, network errors) at `warning` instead of `error`.
  The exception it throws is the error signal; logging it at `error` too produced duplicate events
  in error trackers when the caller also logged the exception.

## [1.0] - 2026-11-30

First stable release: the public API of 0.1 is now covered by semantic versioning. No API changes.

### Added
- `composer test`, `composer phpstan` and `composer coverage-check` scripts.
- CI line-coverage gate (50%), and superseded CI runs are cancelled.

## [0.1] - 2026-11-30

### Added
- `BeeperbzClient` with three send styles: `send()` (plain text), `sendRich()` (rich markup,
  `format=rich`) and `sendMessage()` (structured JSON blocks).
- Immutable `Message` builder with `header`, `section`, `fields`, `divider`, `context`, `image` and
  `buttons` blocks, plus `Button`, `ButtonStyle` and `InlineSyntax`.
- `HttpTransport` with typed errors: `RateLimitedException` (HTTP 429), `TransportException`
  (network errors and any non-2xx), base `BeeperbzException`.
- Token redaction (raw and URL-encoded) in every log record and exception message; redirects are
  never followed. Token parameters are `#[\SensitiveParameter]`, so stack traces do not
  contain the token. Invalid base URLs and unencodable payloads throw `\InvalidArgumentException`.
