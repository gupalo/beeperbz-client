# beeperbz-client Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A public PHP library `gupalo/beeperbz-client` that sends plain, rich-markup and JSON-block messages to a beeperbz `/bz/{token}` endpoint.

**Architecture:** `HttpTransport` owns HTTP, error mapping, logging and token redaction. `BeeperbzClient` turns the three send styles into POST payloads. An immutable `Message` builder of `final readonly` block objects serialises to the server's JSON schema. Layout and tooling copied from `~/www/luchaninov/nicnames-client` (read its files when a step says "copy/adapt").

**Tech Stack:** PHP ≥8.4, symfony/http-client (`HttpClientInterface`, `MockHttpClient` in tests), psr/log, PHPUnit 13, PHPStan 2 level 8.

**Spec:** `.claude/superpowers/specs/2026-11-30-beeperbz-client-design.md` (read it first). Server reference: `git -C ~/www/gupalo/beeperbz show origin/worktree-rich-slack-msg:doc/rich-messages.md`.

## Global Constraints

- Work directly on `main` in `/Users/vl/www/gupalo/beeperbz-client`. No branches, no worktrees. Commit each task; never push.
- Package `gupalo/beeperbz-client`, `type: library`, `license: MIT`; namespace `Gupalo\BeeperbzClient\` → `src/`, tests `Gupalo\BeeperbzClient\Tests\` → `tests/`.
- Require: `php >=8.4`, `psr/log ^3.0`, `symfony/http-client ^7.4 || ^8.0`. Dev: `phpunit/phpunit ^13.0`, `phpstan/phpstan ^2.1`, `monolog/monolog ^3.0` (examples only). No other runtime deps.
- Every PHP file: `declare(strict_types=1);`. Value objects `final readonly`.
- Public repo: no real hostnames, internal URLs or tokens anywhere. Placeholders only: `https://beeperbz.example.com`, `tXXXXXXXXX`.
- No default base URL. No client-side clamping of server limits.
- The token never appears in a log record (message or context) or an exception message — raw or `rawurlencode`d. Redacted URL form: `{baseUrl}/bz/***`.
- Message text/bodies are logged at `debug` only, never at `info` or above.
- `composer install` needs network: if the sandbox blocks it, retry with `allowed_domains` `repo.packagist.org`, `packagist.org`, `api.github.com`, `codeload.github.com`, `objects.githubusercontent.com`.

## Review Focus

1. **Fields with numeric-string or empty keys** (`fields(['1' => 'a'])`, `fields([])`): PHP turns `'1'` into int key and `json_encode` emits a list `["a"]`/`[]`; the server needs an object. Expect `{"1":"a"}` / `{}`. Test in Task 1.
2. **Token with reserved characters** (`a/b?c#d`): must be `rawurlencode`d in the path and redacted in both raw and encoded form. Test in Task 2.
3. **Base URL with trailing slash or path prefix** (`https://beeperbz.example.com/prefix/`): expect `https://beeperbz.example.com/prefix/bz/{token}`. Test in Task 2.
4. **Network error whose message contains the full URL** (Symfony puts the URL in `TransportExceptionInterface` messages): exception message and error log must be redacted. Test in Task 2.
5. **Any 2xx is "accepted"**, regardless of body (`ok`, empty, `202`): no body parsing, no exception. Test in Task 2.

---

### Task 1: Scaffold, enums and `Message` builder

**Files:**
- Create: `composer.json`, `.editorconfig`, `.gitignore`, `LICENSE`, `phpstan.neon`, `phpunit.xml.dist`, `.github/workflows/ci.yml` (copy/adapt from nicnames-client; LICENSE copyright `Gupalo`, current year 2026; `.gitignore` = nicnames' list; composer `description` "PHP client for sending plain and rich messages to a beeperbz server", keywords `beeperbz, slack, telegram, notifications, alerts`, support URLs `https://github.com/gupalo/beeperbz-client/...`)
- Create: `src/InlineSyntax.php`, `src/ButtonStyle.php`, `src/Message.php`, `src/Block/Block.php`, `src/Block/Header.php`, `src/Block/Section.php`, `src/Block/Fields.php`, `src/Block/Divider.php`, `src/Block/Context.php`, `src/Block/Image.php`, `src/Block/Buttons.php`, `src/Block/Button.php`
- Test: `tests/MessageTest.php`

**Interfaces:**
- Produces:
  - `enum InlineSyntax: string { case Markdown = 'markdown'; case Mrkdwn = 'mrkdwn'; }`
  - `enum ButtonStyle: string { case Primary = 'primary'; case Danger = 'danger'; }`
  - `interface Block\Block { /** @return array<string, mixed> */ public function toArray(): array; }`
  - `final readonly class Block\Button { public static function link(string $text, string $url, ?ButtonStyle $style = null): self; public function toArray(): array; }` → `{text, url[, style]}`
  - `final readonly class Message`: `static create(): self`; `header(string $text)`, `section(string $text)`, `fields(array<string, string|int|float|bool> $items)`, `divider()`, `context(string $text)`, `image(string $url, ?string $alt = null)`, `buttons(Button ...$buttons)`, `fallbackText(string $text)`, `inline(InlineSyntax $inline)` — each returns a new `self`; `toArray(): array<string, mixed>`.

- [ ] **Step 1: Scaffold files and `composer install`**; `composer validate --strict` → "./composer.json is valid".
- [ ] **Step 2: Write failing tests** in `tests/MessageTest.php`:
  - `testFullMessageSerialisesToServerSchema`: build `create()->fallbackText('Deploy finished')->inline(InlineSyntax::Markdown)->header('Deploy finished')->section('All checks **green**')->fields(['Service' => 'api', 'Version' => '1.4.2'])->divider()->context('by CI')->image('https://example.com/p.png', 'graph')->buttons(Button::link('Logs', 'https://example.com/logs'), Button::link('Open', 'https://example.com', ButtonStyle::Primary))`; assert `json_encode($m->toArray())` equals `{"text":"Deploy finished","inline":"markdown","blocks":[{"type":"header","text":"Deploy finished"},{"type":"section","text":"All checks **green**"},{"type":"fields","items":{"Service":"api","Version":"1.4.2"}},{"type":"divider"},{"type":"context","text":"by CI"},{"type":"image","url":"https://example.com/p.png","alt":"graph"},{"type":"buttons","items":[{"text":"Logs","url":"https://example.com/logs"},{"text":"Open","url":"https://example.com","style":"primary"}]}]}`.
  - `testOptionalKeysOmitted`: `create()->image('https://example.com/p.png')->toArray()` === `['blocks' => [['type' => 'image', 'url' => 'https://example.com/p.png']]]` (no `text`, `inline`, `alt`).
  - `testFieldsKeepScalarTypesAndAlwaysEncodeAsObject`: `fields(['1' => 'a', 'n' => 3, 'b' => true])` encodes items as `{"1":"a","n":3,"b":true}`; `fields([])` encodes items as `{}`.
  - `testBuilderIsImmutable`: `$a = Message::create(); $b = $a->header('x');` → `$a->toArray()` === `['blocks' => []]`, `$b` has one block, `$a !== $b`.
- [ ] **Step 3: Run** `vendor/bin/phpunit tests/MessageTest.php` → FAIL (classes missing).
- [ ] **Step 4: Implement.** Blocks hold their data and emit `['type' => …, …]`. `Fields::toArray()` returns `'items' => (object) $items` so it always encodes as a JSON object. `Message` keeps `list<Block>`, `?string $text`, `?InlineSyntax $inline`; with-ers clone via `new self(...)`. Empty message → `['blocks' => []]`.
- [ ] **Step 5: Run** `vendor/bin/phpunit` → PASS; `vendor/bin/phpstan analyze --no-progress` → "[OK] No errors".
- [ ] **Step 6: Commit** `git add -A . ':!TASK.md' && git commit -m "Scaffold package and add Message builder"` (TASK.md stays untracked).

### Task 2: `HttpTransport`, exceptions, redaction

**Files:**
- Create: `src/HttpTransport.php`, `src/Exception/BeeperbzException.php`, `src/Exception/TransportException.php`, `src/Exception/RateLimitedException.php`
- Test: `tests/HttpTransportTest.php`, `tests/SpyLogger.php` (extends `Psr\Log\AbstractLogger`, records `list<array{level, message, context}>`)

**Interfaces:**
- Produces:
  - `BeeperbzException extends \RuntimeException`; `TransportException extends BeeperbzException`; `RateLimitedException extends TransportException`.
  - `class HttpTransport { __construct(HttpClientInterface $httpClient, string $baseUrl, ?LoggerInterface $logger = null); /** @param array<string, mixed> $options Symfony request options (body/json) */ public function post(string $token, array $options): void; protected function throwException(int $status): never; }`

- [ ] **Step 1: Write failing tests** (`MockHttpClient` with callback capturing method/URL; base `https://beeperbz.example.com`, token `tXXXXXXXXX`):
  - `testPostsToTokenPath`: method `POST`, URL `https://beeperbz.example.com/bz/tXXXXXXXXX`.
  - `testBaseUrlWithPrefixAndTrailingSlash`: base `https://beeperbz.example.com/prefix/` → `https://beeperbz.example.com/prefix/bz/tXXXXXXXXX`.
  - `testTokenIsRawUrlEncoded`: token `a/b?c#d` → URL ends `/bz/a%2Fb%3Fc%23d`.
  - `testAnyTwoXxIsAccepted` (data provider: `200 'ok'`, `200 ''`, `202 'queued'`): no exception.
  - `testRateLimitedMapsTo429`: 429 → `RateLimitedException`.
  - `testServerErrorMapsToTransportException`: 500 → `TransportException`, not `RateLimitedException`, message contains `500`.
  - `testNetworkErrorIsWrappedAndRedacted`: `MockResponse` with `['error' => 'Could not resolve host for "https://beeperbz.example.com/bz/a%2Fb%3Fc%23d" a/b?c#d']`, token `a/b?c#d` → `TransportException`; message contains neither `a/b?c#d` nor `a%2Fb%3Fc%23d`, contains `***`.
  - `testLogsNeverContainToken` (data provider over success, 429, 500, network error; token `a/b?c#d`): `json_encode($spy->records)` contains neither token form; contains `/bz/***`.
  - `testBodyLoggedOnlyAtDebug`: post with `['body' => ['text' => 'secret-text']]` → every record containing `secret-text` has level `debug`.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/HttpTransportTest.php` → FAIL.
- [ ] **Step 3: Implement.** URL = `rtrim($baseUrl, '/') . '/bz/' . rawurlencode($token)`. `private function redact(string $s, string $token): string` replaces both `rawurlencode($token)` and `$token` (encoded first; skip empty token) with `***`; apply to every log message/context string and exception message. Call `$response->getStatusCode()` inside `try` (it triggers the request); catch `Symfony\Contracts\HttpClient\Exception\ExceptionInterface` → `TransportException(redacted message, 0, $e)` — note `$e` as `previous` still holds the raw message; that is acceptable (document in SECURITY.md) but `getMessage()` must be clean. Debug log `Beeperbz request` (url redacted, options) and `Beeperbz response` (status); error log on failure (url redacted, status or error). ≥400 → `throwException($status)`: 429 → `RateLimitedException('Beeperbz rate limit exceeded (HTTP 429)')`, else `TransportException(sprintf('Beeperbz HTTP %d', $status))`.
- [ ] **Step 4: Run** `vendor/bin/phpunit` → PASS; phpstan → "[OK] No errors".
- [ ] **Step 5: Commit** `git commit -m "Add HttpTransport with error mapping and token redaction"`.

### Task 3: `BeeperbzClient`

**Files:**
- Create: `src/BeeperbzClientInterface.php`, `src/BeeperbzClient.php`
- Test: `tests/BeeperbzClientTest.php`

**Interfaces:**
- Consumes: `HttpTransport::post(string $token, array $options): void`; `Message::toArray()`; `InlineSyntax`.
- Produces: `interface BeeperbzClientInterface { send(string $token, string $text): void; sendRich(string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void; sendMessage(string $token, Message $message): void; }`; `final class BeeperbzClient implements BeeperbzClientInterface { __construct(HttpTransport $transport) }`.

- [ ] **Step 1: Write failing tests** (real `HttpTransport` over `MockHttpClient`; assert on captured request):
  - `testSendPostsFormText`: body (form-decoded with `parse_str`) === `['text' => 'hello']`, `Content-Type` starts `application/x-www-form-urlencoded`.
  - `testSendRichPostsFormatRich`: `sendRich('tXXXXXXXXX', "# Hi\nA:: b")` → `['text' => "# Hi\nA:: b", 'format' => 'rich', 'inline' => 'markdown']`; with `InlineSyntax::Mrkdwn` → `'inline' => 'mrkdwn'`.
  - `testSendMessagePostsJson`: `Content-Type` `application/json`, decoded body equals `Message::create()->header('Hi')->toArray()`.
  - `testUnicodeTextSurvives`: `send(..., 'Привіт 🚀 & <b>')` → decoded `text` identical.
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/BeeperbzClientTest.php` → FAIL.
- [ ] **Step 3: Implement**: `send` → `post($token, ['body' => ['text' => $text]])`; `sendRich` adds `format`, `inline`; `sendMessage` → `['json' => $message->toArray()]`.
- [ ] **Step 4: Run** `vendor/bin/phpunit` → PASS; phpstan → "[OK] No errors".
- [ ] **Step 5: Commit** `git commit -m "Add BeeperbzClient with plain, rich and JSON sends"`.

### Task 4: Docs, example, release hygiene

**Files:**
- Create: `README.md`, `CLAUDE.md`, `SECURITY.md`, `CHANGELOG.md`, `.env.local.example`, `examples/send.php`
- Delete: `TASK.md` (untracked; `rm`)

- [ ] **Step 1: Write docs** adapting nicnames-client's structure.
  - README sections: requirements → install → usage (plain, rich markup with a short syntax table, JSON builder example from Task 1) → errors (`RateLimitedException`, `TransportException`, base `BeeperbzException`) → retries via `RetryableHttpClient` (retry 429 and 5xx; mention POST is not idempotent — a retry after a timeout may duplicate a message) → timeouts (unknown token answers `ok` only after 3–5 s, so don't set a timeout below ~10 s) → logging (debug: redacted URL + body; error: redacted URL + status/error; token never logged) → caveats ("accepted" ≠ delivered; unknown token still returns `ok`, the client cannot detect a bad token) → server limits note (clamped server-side, not by the client) → link to the beeperbz server docs generically (no URL to our servers) → license.
  - `CLAUDE.md`: commands (`composer install`, `vendor/bin/phpunit`, `vendor/bin/phpstan analyze`), architecture in 5 lines, rules: public repo/placeholders only, token redaction invariant, work on `main`.
  - `SECURITY.md`: report via GitHub private advisory; token handling (redacted in logs and messages; `getPrevious()` of `TransportException` may carry the raw Symfony message — don't log previous exceptions verbatim).
  - `CHANGELOG.md`: `## [Unreleased]` → `### Added` list of the three send styles, builder, redaction.
  - `.env.local.example`: `BEEPERBZ_BASE_URL=https://beeperbz.example.com`, `BEEPERBZ_TOKEN=tXXXXXXXXX`.
  - `examples/send.php`: reads `.env.local` via `parse_ini_file`, Monolog to stderr at debug, sends one plain, one rich and one `Message`; usage line in a header comment.
- [ ] **Step 2: Verify** `php -l examples/send.php` → "No syntax errors"; `composer validate --strict` → valid; `vendor/bin/phpunit` and phpstan green.
- [ ] **Step 3: Secret scan** `git grep -nIE 't[A-Za-z0-9]{9,}\b|https?://[^ )"]+' -- . ':!composer.json'` and inspect: only `example.com` / `beeperbz.example.com` / `github.com/gupalo` / `packagist.org` / `php.net`-style public docs hosts allowed; no token-shaped literals other than `tXXXXXXXXX`.
- [ ] **Step 4: Delete `TASK.md` and commit** `git add -A && git commit -m "Add README, security notes, example and changelog"`.
