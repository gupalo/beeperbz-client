# beeperbz-client: design

Approved 2026-11-30.

## Intent

A small, framework-agnostic public PHP library (`gupalo/beeperbz-client`, Packagist, MIT) so any app
can send plain, rich-markup or JSON-block messages to a beeperbz server's `/bz/{token}` endpoint
without knowing whether the token targets Slack or Telegram.

## Goals

- `send()` (plain), `sendRich()` (`format=rich` markup), `sendMessage()` (JSON `blocks`).
- Immutable fluent `Message` builder serialising exactly to the server's JSON schema.
- Token treated as a credential: never in logs or exception messages.
- Same layout, tooling and docs as a sibling client library.

## Non-goals

- No client-side clamping or validation of server limits (server clamps; README documents limits).
- No `Markup` string helper in v0.1 — the `Message` builder covers structured messages; a markup
  builder would duplicate the server parser.
- No Symfony bundle / DI wiring.

## Anti-goals

- Any real hostname, internal URL or token-shaped string in the repo. Placeholders only:
  `https://beeperbz.example.com`, `tXXXXXXXXX`.
- A default base URL (there is no public instance).

## Constraints

- PHP `>=8.4`; CI matrix 8.4 + 8.5; phpunit `^13`, phpstan `^2.1` level 8 on `src` + `tests`.
- Runtime deps: `symfony/http-client` `^7.4 || ^8.0` (used via `HttpClientInterface`), `psr/log`
  `^3.0`. Other Symfony components are allowed if they earn their place; none are planned.
- Server rich API lives in `gupalo/beeperbz` PR #12 (open at design time). Build against
  `doc/rich-messages.md` on that branch; do not tag `v0.1.0` until #12 is merged.
- Work on `main`, no branches/worktrees; commit only, push when asked.

## Approaches

1. **Transport + client + builder (chosen).** Mirrors the sibling client library: `HttpTransport` owns HTTP,
   errors, logging and redaction; `BeeperbzClient` maps the three send styles to request payloads;
   `Message` builds blocks. Testable with `MockHttpClient`; familiar to the owner.
2. Single client class doing HTTP directly — fewer files, but mixes redaction/error mapping with
   payload building and diverges from the sibling libraries.
3. Markup-string builder instead of JSON blocks — reuses one wire format but duplicates the server
   parser and needs escaping rules; rejected.

## Design

- `HttpTransport(HttpClientInterface $httpClient, string $baseUrl, ?LoggerInterface $logger = null)`
  - `post(string $token, array $options): void` (form or json body); URL
    `rtrim($baseUrl,'/') . '/bz/' . rawurlencode($token)`.
  - Always POST. 2xx → return. 429 → `RateLimitedException`. Other ≥400 → `TransportException`
    (status in message). Network/HttpClient exceptions → `TransportException` (previous kept at design time, but
    the message is redacted: any occurrence of the raw or encoded token replaced by `***`).
  - Logging: debug on request/response with redacted URL (`…/bz/***`), status; body only at debug.
    Error log on failures, redacted. Info level never carries message text.
  - `protected` hook for exception mapping (as in nicnames) so subclasses can extend.
- Exceptions (`Gupalo\BeeperbzClient\Exception\`): `BeeperbzException` (base, extends
  `RuntimeException`), `TransportException`, `RateLimitedException` (extends `TransportException`
  is acceptable; builder's call — keep it catchable as `BeeperbzException`).
- `BeeperbzClientInterface` + `BeeperbzClient(HttpTransport $transport)`:
  - `send(string $token, string $text): void` → form `text`.
  - `sendRich(string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void`
    → form `text`, `format=rich`, `inline`.
  - `sendMessage(string $token, Message $message): void` → JSON body from `$message->toArray()`.
- `Message` (`final readonly`, immutable; each method returns a new instance):
  `create()`, `header(string)`, `section(string)`, `fields(array<string, string|int|float|bool>)`,
  `divider()`, `context(string)`, `image(string $url, ?string $alt = null)`,
  `buttons(Button ...$buttons)`, `fallbackText(string)`, `inline(InlineSyntax)`, `toArray()`.
  Omit `text`/`inline` keys when unset; omit `alt`/`style` when null.
- Blocks: `final readonly` value objects under `Block\` implementing a `Block` interface with
  `toArray()`. `Button::link(string $text, string $url, ?ButtonStyle $style = null)`.
- Enums: `InlineSyntax` (`Markdown='markdown'`, `Mrkdwn='mrkdwn'`), `ButtonStyle`
  (`Primary='primary'`, `Danger='danger'`).
- Tests: `MockHttpClient`/`MockResponse` for each send style (method, URL, body), 429/500/network
  mapping, redaction in exception messages and in logged context (spy logger), builder
  serialisation and immutability.
- Repo files copied/adapted from nicnames-client: `composer.json`, `CLAUDE.md`, `README.md`,
  `SECURITY.md`, `CHANGELOG.md`, `LICENSE`, `.editorconfig`, `.gitignore`, `phpstan.neon`,
  `phpunit.xml.dist`, `.github/workflows/ci.yml`, `.env.local.example`, `examples/send.php`.
- README: install, plain/rich/JSON usage, retries via `RetryableHttpClient`, logging (what is
  logged at which level), the "unknown token still returns ok after 3–5 s" caveat, server limits
  as a short note, generic link to the server docs.

## Left to the builder

File-level structure inside `src/`, exact exception constructor shapes, README wording, whether
`RateLimitedException` extends `TransportException`.

## Release (owner, after #12 merges)

Tag `v0.1.0`, submit to packagist.org, enable the GitHub → Packagist integration. Before every
push: `git grep` for real hostnames and token-shaped strings returns nothing.

## Superseded during implementation

- No chained previous exception: `TransportException` carries only the redacted message.
- Only 2xx is accepted; redirects are disabled (`max_redirects` forced to 0), so 3xx is an error.
- Tokens `''`, `.` and `..` are rejected with `\InvalidArgumentException` before any request.
- `#[\SensitiveParameter]` on every `$token` parameter keeps the token out of stack traces.
- Symfony's `HttpClient\Exception\InvalidArgumentException` (invalid base URL, NAN or malformed
  UTF-8 in JSON) is mapped to `\InvalidArgumentException` with a redacted message, not `TransportException`.
