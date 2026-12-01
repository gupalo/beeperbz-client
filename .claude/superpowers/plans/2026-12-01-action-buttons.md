# Action buttons and app callbacks (1.7) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Action-button builders (`bz:ack`, `bz:snooze:1h|24h`, `bz:reply`, `app:<payload>`) and a signed-callback verifier + DTO for beeperbz app callbacks.

**Architecture:** Extend `Block\Button` with named constructors and `toMarkup()`; add a `SnoozePeriod` enum. New `Callback/` namespace: `CallbackVerifier` (strings in, no HTTP framework), `ActionCallback` DTO, `InvalidCallbackException`.

**Tech Stack:** PHP 8.4, PHPUnit 13, PHPStan level 8.

**Spec:** `.claude/superpowers/specs/2026-12-01-action-buttons-design.md`

## Global Constraints

- PHP 8.4+, `declare(strict_types=1)` in every file; namespace `Gupalo\BeeperbzClient` (tests `Gupalo\BeeperbzClient\Tests`).
- Public repo: placeholders only (`https://beeperbz.example.com`, `tXXXXXXXXX`, secret `sXXXXXXXXX`). No real hosts, tokens or secrets.
- The callback secret must never appear in exception messages, `var_dump`/`print_r`/`var_export`/`(array)` output, or serialized form (store it as `\SensitiveParameterValue`, like `BeeperbzHandler::$token`).
- Work on `main`, no branches/worktrees. Commit messages end with `Claude-Session: https://claude.ai/code/session_01Xzdukbad6vjANDeMgDc4Pn`.
- Gates: `composer test`, `composer phpstan` (run PHPStan outside the sandbox: opcache lock in /tmp).
- Payload regex exactly `^[A-Za-z0-9._:-]{1,64}$` (use `/D`). Tolerance default 300 s.

## Review Focus

- Timestamp header with non-digits, sign, whitespace, or empty → reject (false / exception), never cast `"12abc"` to 12.
- Signature header without `v1=` prefix, uppercase hex, or a different version (`v2=`) → reject.
- Body that is valid JSON but not an object (e.g. `[]`, `"x"`, `null`) or has wrong field types (`message.id` as string) → `malformed body: <field>`, no TypeError.
- Label `"  "` on an action button → default label; label with `]`/`*` in `toMarkup()` → escaped.
- `clicked_at` not parseable as ISO-8601 → `malformed body: clicked_at`.

---

### Task 1: Action buttons

**Files:**
- Create: `src/SnoozePeriod.php`
- Modify: `src/Block/Button.php`
- Test: `tests/Block/ButtonTest.php` (new)

**Interfaces:**
- Produces:
  - `enum SnoozePeriod: string { case OneHour = '1h'; case OneDay = '24h'; }` in `Gupalo\BeeperbzClient`.
  - `Button::ack(string $text = 'Ack', ?ButtonStyle $style = null): self`
  - `Button::snooze(SnoozePeriod $period, ?string $text = null, ?ButtonStyle $style = null): self` — default label `Snooze 1h` / `Snooze 24h`
  - `Button::reply(string $text = 'Reply', ?ButtonStyle $style = null): self` — docblock: Slack only, dropped on Telegram
  - `Button::app(string $text, string $payload, ?ButtonStyle $style = null): self` — default label = payload; throws `\InvalidArgumentException('Invalid app action payload: expected 1-64 chars of A-Z a-z 0-9 . _ : -')`
  - `Button::toMarkup(): string`
  - `Button::link()` unchanged (no label defaulting).

- [ ] **Step 1: Write failing tests** in `tests/Block/ButtonTest.php`:
  - `testAckToArray`: `Button::ack()->toArray() === ['text' => 'Ack', 'action' => 'bz:ack']`
  - `testSnoozeDefaults`: OneHour → `['text' => 'Snooze 1h', 'action' => 'bz:snooze:1h']`; OneDay → `['text' => 'Snooze 24h', 'action' => 'bz:snooze:24h']`
  - `testReplyAndStyle`: `Button::reply(style: ButtonStyle::Primary)->toArray() === ['text' => 'Reply', 'action' => 'bz:reply', 'style' => 'primary']`
  - `testAppButton`: `Button::app('Approve', 'deploy.42', ButtonStyle::Danger)->toArray() === ['text' => 'Approve', 'action' => 'app:deploy.42', 'style' => 'danger']`
  - `testBlankLabelGetsDefault`: `Button::app('  ', 'reject:42')` text `reject:42`; `Button::ack(' ')` text `Ack`
  - `testInvalidPayloadThrows` (data provider): `''`, `str_repeat('a', 65)`, `'a b'`, `'é'`, `"a\n"`, `'a/b'` → `InvalidArgumentException`; message does not contain the payload. `str_repeat('a', 64)` and `'A-z_0.9:x'` accepted.
  - `testToMarkup`: `Button::app('Approve', 'deploy.42', ButtonStyle::Primary)->toMarkup() === '[Approve](app:deploy.42){button primary}'`; `Button::ack()->toMarkup() === '[Ack](bz:ack){button}'`; `Button::link('Logs', 'https://beeperbz.example.com/logs')->toMarkup() === '[Logs](https://beeperbz.example.com/logs){button}'`; `Button::ack('a]*b')->toMarkup() === '[a\]\*b](bz:ack){button}'`
  - `testMessageJson`: `(new Message())->buttons(Button::ack(), Button::link('Logs', 'https://beeperbz.example.com'))` → JSON items `[{"text":"Ack","action":"bz:ack"},{"text":"Logs","url":"https://beeperbz.example.com"}]` (check how `MessageTest` builds/serialises a Message and follow it).
- [ ] **Step 2:** `composer test -- --filter ButtonTest` → FAIL.
- [ ] **Step 3:** Implement. Button holds either a url or an action ref (one private constructor; `toArray()` emits exactly one of `url`/`action`, then `style` when set). `toMarkup()` uses `Markup::escape()` on the label.
- [ ] **Step 4:** `composer test` and `composer phpstan` → green.
- [ ] **Step 5:** Commit `Action buttons: ack, snooze, reply and app refs; Button::toMarkup()`.

### Task 2: Callback verifier and DTO

**Files:**
- Create: `src/Callback/CallbackVerifier.php`, `src/Callback/ActionCallback.php`, `src/Callback/InvalidCallbackException.php`
- Test: `tests/Callback/CallbackVerifierTest.php`, `tests/Callback/ActionCallbackTest.php`

**Interfaces:**
- Produces:
  - `final class InvalidCallbackException extends \Gupalo\BeeperbzClient\Exception\BeeperbzException`
  - `final class CallbackVerifier`:
    - `__construct(#[\SensitiveParameter] string $secret, int $tolerance = 300)` — `''` secret or negative tolerance → `\InvalidArgumentException`
    - `verify(string $rawBody, ?string $timestamp, ?string $signature, ?int $now = null): bool` — `$now` defaults to `time()`
    - `parse(string $rawBody, ?string $timestamp, ?string $signature, ?int $now = null): ActionCallback` — throws `InvalidCallbackException` with message `invalid signature`, `timestamp outside the allowed window`, or (from the DTO) `malformed body: <field>`
    - `__debugInfo()` without the secret, `__serialize()`/`__unserialize()` throw `\LogicException`
  - `final readonly class ActionCallback` with public readonly props: `string $action`, `string $label`, `int $messageId`, `string $messageText`, `string $platform`, `string $userId`, `string $userName`, `string $tokenName`, `\DateTimeImmutable $clickedAt`
    - `static fromJson(string $json): self` — throws `InvalidCallbackException('malformed body: <field>')`; field names as in JSON with dots (`message.id`, `user.name`, `clicked_at`); invalid JSON or non-object → `malformed body: json`; `type` must equal `"action"` → else `malformed body: type`. Unknown extra fields ignored.
    - `static reply(string $text): string` — `json_encode(['text' => $text])` with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; to send with `Content-Type: application/json` and any 2xx.

Verification rules (in this order in `verify`): timestamp and signature non-null; timestamp matches `/^\d{1,12}$/D` else false; `abs($now - (int) $ts) > $tolerance` → false; `hash_equals('v1=' . hash_hmac('sha256', "v1:$ts:$rawBody", $secret), $signature)`. `parse()` distinguishes the two failure messages (window vs signature) and only then calls `ActionCallback::fromJson()`.

- [ ] **Step 1: Write failing tests.** Fixture body = the doc example:
  `{"type":"action","action":"deploy.42","label":"Approve","message":{"id":123,"text":"# Deploy 42\n..."},"user":{"platform":"slack","id":"U0123","name":"Ann"},"token":"alerts","clicked_at":"2026-12-01T12:00:00+00:00"}`, secret `sXXXXXXXXX`, ts `1764590000`, `$now = 1764590000`, signature computed in the test with `hash_hmac`.
  - verifier: valid → true; body changed by one byte → false; `$now = ts + 301` and `ts - 301` → false, `ts + 300` → true; timestamp `'12abc'`, `''`, `'-5'`, `' 1764590000'`, null → false; signature null, without `v1=`, uppercase hex, `v2=`-prefixed → false; other secret → false.
  - `parse` valid → ActionCallback with every field asserted (`clickedAt->format(DATE_ATOM) === '2026-12-01T12:00:00+00:00'`); bad signature → exception message exactly `invalid signature`; stale → `timestamp outside the allowed window`.
  - secret redaction: `var_dump`, `print_r`, `var_export`, `(array)` cast output and every exception message never contain `sXXXXXXXXX`; `serialize()` throws `\LogicException`; constructor `''` and tolerance `-1` throw `\InvalidArgumentException`.
  - DTO (`fromJson`, data provider): `'[]'`, `'"x"'`, `'null'`, `'{'` → `malformed body: json`; type `"other"` → `malformed body: type`; `message.id` `"123"` → `malformed body: message.id`; missing `user.name` → `malformed body: user.name`; `clicked_at` `"yesterday-ish"` → `malformed body: clicked_at`; extra field `"extra":1` → accepted.
  - `reply('Deployed ✅ by **Ann**') === '{"text":"Deployed ✅ by **Ann**"}'`.
- [ ] **Step 2:** `composer test -- --filter Callback` → FAIL.
- [ ] **Step 3:** Implement. `clicked_at` parsing: `\DateTimeImmutable::createFromFormat(DATE_ATOM, …)` falling back to `DATE_RFC3339_EXTENDED`; false → malformed.
- [ ] **Step 4:** `composer test`, `composer phpstan` → green.
- [ ] **Step 5:** Commit `Callback verifier and ActionCallback for app action buttons`.

### Task 3: Docs and release notes

**Files:**
- Modify: `README.md`, `CHANGELOG.md`, `CLAUDE.md`

- [ ] **Step 1:** README: under "JSON message builder" add a "#### Action buttons" subsection (table of constructors → refs, default labels, `bz:reply` Slack only, `app:` needs a callback URL on the token or it shows as plain text, invalid payload throws, `toMarkup()` for `sendRich`, first decisive click wins). New `### Handling app callbacks` section after "Exception alerts": plain-PHP example using `php://input` and `$_SERVER['HTTP_X_BEEPER_TIMESTAMP']`/`HTTP_X_BEEPER_SIGNATURE`, 401 on `InvalidCallbackException`, reply with `ActionCallback::reply()`; contract notes: 10 s timeout, no retry (make handler fast and idempotent), redirects not followed, reply ≤300 chars inline Markdown, secret from beeperbz admin (Tokens → edit). Placeholder secret only.
- [ ] **Step 2:** CHANGELOG: `## [1.7] - 2026-12-01` under `[Unreleased]` with `### Added` entries; requires beeperbz server with PR #17.
- [ ] **Step 3:** CLAUDE.md Architecture: add `SnoozePeriod`, action `Button` constructors, `Callback/` line (secret held as `SensitiveParameterValue`, same redaction rule as the token). Rules: extend the "does not clamp or validate content" line with "— exception: action refs (`Button::app()` payload) are identifiers and are validated".
- [ ] **Step 4:** `composer test`, `composer phpstan` green; commit `Docs: action buttons and app callbacks (1.7)`.
