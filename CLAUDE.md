# CLAUDE.md

## Project

Framework-agnostic PHP client for the beeperbz server's `/bz/{token}` endpoint: plain text, rich
markup (`format=rich`) and structured JSON block messages. Public repository on packagist.

## Commands

- `composer install` - install dependencies
- `composer test` - run tests
- `composer phpstan` - static analysis (level 8: src, tests, examples, bin)
- `composer coverage-check` - tests with the 50% line-coverage gate CI enforces
- `php examples/send.php` - manual smoke test against a real server (needs `.env.local`, gitignored)

## Architecture

- `BeeperbzClient` (`BeeperbzClientInterface`) - `send` (plain), `sendRich` (`format=rich`), `sendMessage` (JSON); always POST. `create()` factory: 15 s timeout, no retries, no Symfony logger
- `HttpTransport` - builds `{baseUrl}/bz/{rawurlencode(token)}`, logs, maps errors, redacts the token
- `Message` + `Block/*` - immutable builder; `toArray()` serialises to the server's JSON schema
- `Markup::escape()` - backslash-escapes the server's 32-char ASCII punctuation set (keep in sync with the server's doc/rich-messages.md)
- `InlineSyntax`, `ButtonStyle` - enums for `inline` and button `style`
- `SnoozePeriod` - enum (`1h`, `24h`) for `Button::snooze()`; `Block/Button` also has `ack()`, `reply()`, `app()` (action refs `bz:*` / `app:<payload>`) and `toMarkup()`
- `Callback/` - `CallbackVerifier` (HMAC-SHA256 + replay window; secret held as `SensitiveParameterValue`, same redaction rule as the token), `ActionCallback` (parsed body, `reply()`), `InvalidCallbackException`
- `Testing/` - `NullBeeperbzClient`, `InMemoryBeeperbzClient` + `SentMessage`: shipped doubles for apps' tests
- `PendingSend` - handle from `sendAsync`/`sendRichAsync`/`sendMessageAsync`; `wait()` is idempotent, an unwaited one is checked in its destructor
- `DeferredBeeperbzClient` - queues sends, `flush()` (and `reset()`) fires them concurrently and throws `DeferredSendException`; destructor flushes and swallows
- `Monolog/BeeperbzHandler` - buffering handler, one summary message per flush/close/reset; the only place Monolog is referenced (`require-dev` + `suggest`)
- `Internal/Text` - @internal text helpers (scrub, cap, fence, header) shared by `Message::fromThrowable()` and the Monolog handler
- `Monolog/*DedupeStore` - @internal stores for the handler's repeat suppression: in-process array, or PSR-16 (`psr/simple-cache` is `require-dev` + `suggest`, referenced only in `src/Monolog/`); keys are `beeperbz.` + hash incl. the token
- `Cli/Application` + `bin/beeperbz` - `run()` is testable with injected argv/env/streams/http; the bin is a thin wrapper; exit 0/1/2
- `Exception/` - `BeeperbzException` > `TransportException` > `RateLimitedException` (429)

## Rules

- Public repo: placeholders only (`https://beeperbz.example.com`, `tXXXXXXXXX`). No real hostnames, tokens or internal URLs, ever.
- Token redaction invariant: the token must never appear in a log record or exception message (raw or URL-encoded). Keep the tests that assert it. No exception chaining that could carry the raw URL.
- Redirects are never followed; only 2xx is accepted.
- The client does not clamp or validate content; the server does — exception: action refs (`Button::app()` payload) are identifiers and are validated.
- Small repo: commit directly to `main`.
- Versions are `MAJOR.MINOR` only: every release, including fix-only ones, bumps the minor (1.5, 1.6, … 1.10, 1.11). Never tag a patch version such as `1.5.1`; use the same number in the CHANGELOG heading and commit message.

## Code style

- PHP 8.4+, `declare(strict_types=1)` in every file
- Namespace `Gupalo\BeeperbzClient` (tests `Gupalo\BeeperbzClient\Tests`)
- `final readonly` value objects
- Tests use `MockHttpClient` + `MockResponse`; PHPStan level 8, PHPUnit 13
