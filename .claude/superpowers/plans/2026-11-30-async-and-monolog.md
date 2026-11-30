# beeperbz-client 1.3 (async sends + Monolog handler) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add `PendingSend`, async methods on `BeeperbzClient`, `DeferredBeeperbzClient` and a buffering Monolog `BeeperbzHandler`, released as 1.3.

**Architecture:** `HttpTransport::start()` issues the request and returns a `PendingSend`. `post()` becomes `start()->wait()`, so the sync and async paths share one implementation of status mapping, logging and redaction. `DeferredBeeperbzClient` queues the interface calls and flushes them through the async methods. `BeeperbzHandler` buffers Monolog records and sends one `Message`.

**Tech Stack:** PHP 8.4+, symfony/http-client (`MockHttpClient`/`MockResponse` in tests), psr/log, monolog/monolog ^3 (require-dev + suggest), PHPUnit 13, PHPStan level 8.

**Spec:** `.claude/superpowers/specs/2026-11-30-async-and-monolog-design.md` (binding; read it before each task).

## Global Constraints

- PHP >= 8.4. `declare(strict_types=1)` in every file. Namespace `Gupalo\BeeperbzClient` (tests: `Gupalo\BeeperbzClient\Tests`).
- The token must never appear, raw or `rawurlencode`d, in a log record, exception message, `var_dump`/`print_r` output or `serialize()` output. `#[\SensitiveParameter]` goes on every `$token` parameter. Never chain a previous exception that could carry the raw URL.
- Redirects are never followed (`max_redirects` 0). Only 2xx is accepted.
- A failed request is logged once, at `warning`, by the transport. Destructors never throw and never log a second time.
- `BeeperbzClientInterface` must not change.
- Monolog is referenced only under `src/Monolog/`. `monolog/monolog` stays in `require-dev` and gains a `suggest` entry.
- Placeholders only: `https://beeperbz.example.com`, `tXXXXXXXXX`. No real hosts or tokens.
- Work on `main` (no branches or worktrees). Commit after each task. Do not push or tag.
- Gates: `composer test`, `composer phpstan` (needs to run outside the sandbox: opcache lock in /tmp), `composer coverage-check`.

## Review Focus

1. A `PendingSend` dropped without `wait()` against a 500 or a network error: there must be no exception from Symfony's response destructor, and exactly one `warning`. Test in Task 1.
2. `var_dump`/`print_r`/`serialize` of `PendingSend`, `DeferredBeeperbzClient` and `BeeperbzHandler` holding a token: the token must not appear, and serialization must throw `\LogicException`. Tested in Tasks 1, 2 and 3.
3. A `flush()` that throws halfway, followed by another `flush()` or the destructor: nothing is sent twice. Test in Task 2.
4. A log record containing "```" or a very long message: the fence stays intact and the header stays at most 150 chars. Test in Task 3.
5. The client used by the handler logs into the same Monolog stack while a send is in progress: there must be no recursion. Test in Task 3.

---

### Task 1: `PendingSend`, `HttpTransport::start()`, async client methods

**Files:**
- Create: `src/PendingSend.php`
- Modify: `src/HttpTransport.php`, `src/BeeperbzClient.php`
- Test: `tests/PendingSendTest.php` (new), `tests/BeeperbzClientTest.php`; the existing `tests/HttpTransportTest.php` must pass unchanged

**Interfaces:**
- Produces:
  - `HttpTransport::start(#[\SensitiveParameter] string $token, array $options): PendingSend`
  - `HttpTransport::post()` keeps its signature; its body is `start()->wait()`.
  - `final class PendingSend` with `wait(): void`, `isDone(): bool`, `__destruct()`, `__debugInfo(): array`, and `__serialize()`/`__unserialize()` that throw `\LogicException`. The constructor is `@internal`.
  - On `BeeperbzClient`: `sendAsync(string $token, string $text): PendingSend`, `sendRichAsync(string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): PendingSend`, `sendMessageAsync(string $token, Message $message): PendingSend`. The sync methods become `…Async(...)->wait()`.
  - `protected HttpTransport::throwException(int $status): never` still decides the exception type. `PendingSend` must call it on the transport, for example through a non-public method on `HttpTransport` that `PendingSend` invokes with a closure bound to the transport, or another means. The approach is the builder's choice, as long as a subclass override of `throwException` takes effect on both paths.

- [ ] **Step 1: Write failing tests in `tests/PendingSendTest.php`.** Use the `MockHttpClient` callback pattern from `HttpTransportTest`, with a `$calls` counter incremented in the factory callback, plus `SpyLogger`:
  - `testStartIssuesRequestWithoutReadingStatus`: `start()` with a `MockResponse('', ['http_code' => 500])` returns a `PendingSend`; `$calls === 1`; no exception; `isDone()` is false. Then `wait()` throws `TransportException` with message `'Beeperbz HTTP 500'`.
  - `testWaitMapsLikePost` (data provider: 200 returns; 429 → `RateLimitedException`; 500 → `TransportException`; network error → `TransportException` whose message has no token).
  - `testSecondWaitRethrowsSameInstanceWithoutNewRequestOrLog`: catch `$e1` and `$e2` from two `wait()` calls; `assertSame($e1, $e2)`; `$calls === 1`; the count of `warning` records is 1.
  - `testSecondWaitAfterSuccessReturns`: two `wait()` calls on 200 succeed; `isDone()` is true.
  - `testDestructorOfUnwaitedFailureLogsOnceAndDoesNotThrow` (data provider: 500 and network): `start(...)` without assigning the result, or `unset($pending)`; no exception escapes; exactly one record with level `warning`.
  - `testDebugAndSerializeNeverExposeToken`: with the token `'a/b?c#d'`, the output of `print_r($pending, true)` and of `var_export`-free `var_dump` (capture with `ob_start`) contains neither `a/b?c#d` nor `a%2Fb%3Fc%23d`. `serialize($pending)` throws `\LogicException`. Call `wait()` afterwards so the destructor stays quiet.
  - In `tests/BeeperbzClientTest.php`, `testAsyncMethodsSendSamePayloadsAsSync`: for each of the three pairs, the captured method, URL and body of the async call followed by `wait()` equal those of the sync call.

- [ ] **Step 2: Run `vendor/bin/phpunit`.** Expected: the new tests fail because `start`, `PendingSend` and `sendAsync` are undefined. The existing tests pass.

- [ ] **Step 3: Implement.** Move the code after `request()` in `post()` (status read, error mapping, warning and debug logs, redaction) behind `PendingSend::wait()`. Keep each message string and log context key identical to 1.2.
  - `wait()` stores either "succeeded" or the thrown exception and replays it on later calls.
  - Symfony's `HttpClientInvalidArgument` mapping remains at `request()` time inside `start()`.
  - Token validation and the debug request log also stay in `start()`.

- [ ] **Step 4: Run `vendor/bin/phpunit` and `composer phpstan`.** Expected: all pass, including every pre-existing `HttpTransportTest` test unchanged.

- [ ] **Step 5: Commit.** Run `git add src tests` and then `git commit -m "Add PendingSend, HttpTransport::start() and async send methods"`.

### Task 2: `DeferredBeeperbzClient` and `DeferredSendException`

**Files:**
- Create: `src/DeferredBeeperbzClient.php`, `src/Exception/DeferredSendException.php`
- Test: `tests/DeferredBeeperbzClientTest.php`

**Interfaces:**
- Consumes: `BeeperbzClient::send*Async(): PendingSend` and `PendingSend::wait()` from Task 1, `InMemoryBeeperbzClient` from `src/Testing`.
- Produces:
  - `final class DeferredBeeperbzClient implements BeeperbzClientInterface, \Countable`. Its constructor is `__construct(BeeperbzClientInterface $client)`. It has `flush(): void`, `count(): int`, `__destruct()`, `__debugInfo()`, and a serialization guard that throws `\LogicException`.
  - `final class DeferredSendException extends BeeperbzException` with `__construct(list<\Throwable> $failures)` and `getFailures(): list<\Throwable>`. Its message is `sprintf('%d deferred beeperbz send(s) failed; first: %s', count, first->getMessage())`. No previous exception is chained.

- [ ] **Step 1: Write failing tests:**
  - `testQueueSendsNothingUntilFlush`: three calls through a `MockHttpClient` give `$calls === 0` and `count() === 3`. After `flush()`, `$calls === 3`, the URLs and bodies are in queue order, and `count() === 0`.
  - `testRequestsOverlap`: the `MockHttpClient` factory records an event `start:N` for each request. Each `MockResponse` is a generator-bodied response, or uses an `on_progress`/info callback that records `read:N`. Assert that every `start` precedes the first `read`. If `MockResponse` cannot observe the read order, assert instead that all three requests were issued before `flush()` reads any status, for example with the `$calls` counter checked inside the first response's body generator.
  - `testPartialFailureSendsAllAndThrowsAggregate`: responses are 200, 500 and 200. All three are sent, and `DeferredSendException` has `getFailures()` count 1, holding a `TransportException` with message `'Beeperbz HTTP 500'`. The queue is empty afterwards, and a second `flush()` sends nothing.
  - `testInvalidTokenSurfacesAtFlush`: queue `send('', 'x')` plus one valid send. `flush()` throws `DeferredSendException`, whose failures contain an `\InvalidArgumentException`. The valid send went out.
  - `testFallsBackToSyncForOtherImplementations`: wrap an `InMemoryBeeperbzClient`; queue `send`, `sendRich` (`Mrkdwn`) and `sendMessage`. After `flush()`, `getSent()` holds those three entries with matching fields, in order.
  - `testDestructorFlushesAndSwallows`: queue a send that gets a 500, then `unset($deferred)`. The request was made and no exception escapes.
  - `testDebugAndSerializeNeverExposeToken`: same assertions as in Task 1, with the token `'a/b?c#d'` queued. Flush or clear the queue at the end of the test.

- [ ] **Step 2: Run `vendor/bin/phpunit tests/DeferredBeeperbzClientTest.php`.** Expected: FAIL because the class is not found.

- [ ] **Step 3: Implement.**
  - The queue holds `[method, token, args]` entries.
  - `flush()` swaps the queue out first.
  - When the inner client `instanceof BeeperbzClient`, it calls every `…Async()` first. A start-time `\Throwable` is recorded as a failure. Then it waits on each handle in order.
  - Any other client is called with its sync methods in order. Every `\Throwable` is collected.

- [ ] **Step 4: Run `vendor/bin/phpunit` and `composer phpstan`.** Expected: PASS.

- [ ] **Step 5: Commit.** Run `git add src tests` and then `git commit -m "Add DeferredBeeperbzClient with concurrent flush"`.

### Task 3: Monolog `BeeperbzHandler`

**Files:**
- Create: `src/Monolog/BeeperbzHandler.php`
- Modify: `composer.json`. Add `"suggest": {"monolog/monolog": "^3.0, for Monolog\\BeeperbzHandler (log alerts to chat)"}` and keep `monolog/monolog` in `require-dev`.
- Test: `tests/Monolog/BeeperbzHandlerTest.php`

**Interfaces:**
- Consumes: `BeeperbzClientInterface`, `Message` (builder: `header`, `fields`, `section`, `context`, `fallbackText`), `InMemoryBeeperbzClient`/`SentMessage` for assertions, and `Message::toArray()` for inspecting blocks.
- Produces: `final class BeeperbzHandler extends Monolog\Handler\AbstractHandler`.
  - Its constructor is `__construct(BeeperbzClientInterface $client, #[\SensitiveParameter] string $token, int|string|Level $level = Level::Error, bool $bubble = true, int $maxRecords = 10, ?string $title = null)`.
  - Methods: `handle(LogRecord $record): bool`, `flush(): void`, `close(): void`, `reset(): void`, `__debugInfo()`, and a serialization guard that throws `\LogicException`.

- [ ] **Step 1: Write failing tests.** Build each `LogRecord` with a fixed `datetime` so the time in the output is deterministic.
  - `testNothingSentUntilFlush`: handling two `Error` records leaves `getSent()` empty. After `flush()`, exactly 1 `SentMessage` exists with method `sendMessage` and the given token.
  - `testCloseAndResetFlush`: each of `close()` and `reset()` sends a buffered record. A flush with an empty buffer sends nothing.
  - `testBelowLevelIgnoredAndBubble`: a `Warning` record with level `Error` is not buffered, and `handle()` returns `false`. An `Error` record makes `handle()` return `false` with `bubble=true` and `true` with `bubble=false`.
  - `testMessageLayout`: two records, `Error 'db down'` with `context['exception'] = new \RuntimeException('conn refused')`, and `Critical 'queue stuck'`, both on channel `app`.
    - The header is `'CRITICAL: db down'`.
    - The fields are `{Channel: app, Level: CRITICAL, Records: 2}`.
    - One section starts with "```" and contains both records as lines `HH:MM:SS LEVEL message`, followed by `RuntimeException: conn refused`.
    - `toArray()['text']` equals the header.
  - `testTitleOverridesHeader`.
  - `testMaxRecordsAddsMoreContext`: `maxRecords=2` and 5 records give 2 record lines, `Records: 5`, and a context block `'+3 more'`.
  - `testFenceCannotBeClosedByRecord`: a message `"a```b"` appears in the section as `"a'''b"`, and the section has exactly two "```" occurrences.
  - `testLongHeaderTrimmedTo150`: the header string is at most 150 characters, counted with `mb_strlen`.
  - `testThrowingClientIsSwallowed`: a client whose `sendMessage` throws `TransportException`. `flush()` does not throw, and the buffer is cleared, so a second flush makes no call.
  - `testReentrantRecordsDuringSendAreDropped`: a client whose `sendMessage` calls `$handler->handle(new Error record)` before recording. After the flush, exactly one send has happened, and a following `flush()` sends nothing.
  - `testDebugAndSerializeNeverExposeToken`.

- [ ] **Step 2: Run `vendor/bin/phpunit tests/Monolog`.** Expected: FAIL because the class is not found.

- [ ] **Step 3: Implement.** Follow the spec's "Monolog\BeeperbzHandler" section.
  - `isHandling()` comes from `AbstractHandler`.
  - The buffer is `list<LogRecord>` plus a total count.
  - A `$sending` flag makes `handle()` return `false === $this->bubble` without buffering while a send is in progress.
  - `flush()` swaps the buffer out before sending and wraps the send in `try { … } catch (\Throwable) {}`.

- [ ] **Step 4: Run `vendor/bin/phpunit`, `composer phpstan`, and `composer validate --strict`.** Expected: PASS.

- [ ] **Step 5: Commit.** Run `git add src tests composer.json` and then `git commit -m "Add buffering Monolog BeeperbzHandler"`.

### Task 4: Documentation and 1.3 changelog

**Files:**
- Modify: `README.md`, `CHANGELOG.md`, `CLAUDE.md`

**Interfaces:**
- Consumes: the public API from Tasks 1 to 3.

- [ ] **Step 1: Update `README.md`.**
  - Add an "Async sending" section after "JSON message builder". It covers:
    - `sendAsync()` with `wait()`, plus the note that an unwaited handle is checked and logged on destruction;
    - `DeferredBeeperbzClient` with `flush()` and `DeferredSendException::getFailures()`;
    - a Symfony `kernel.terminate` listener snippet that calls `flush()`, using `#[AsEventListener(KernelEvents::TERMINATE)]`, and a matching `console.terminate` snippet;
    - the advice to call `flush()` explicitly.
  - Add a "Monolog handler" section with:
    - plain PHP construction;
    - a Symfony `config/packages/monolog.yaml` service handler snippet (`type: service`, `id: ...`) with the service definition passing `%env(BEEPERBZ_ALERTS_TOKEN)%`;
    - the buffering, swallow and fenced-code behaviour;
    - the advice to use a plain `BeeperbzClient`, not a deferred one;
    - `composer require monolog/monolog` if it is not already installed.
  - Use placeholders only.

- [ ] **Step 2: Update `CHANGELOG.md`.** Add `## [1.3] - 2026-11-30` under `[Unreleased]`, with an "Added" list covering `PendingSend`/async methods, `DeferredBeeperbzClient`/`DeferredSendException` and `Monolog\BeeperbzHandler`. Update `CLAUDE.md` Architecture with one line each for `PendingSend`, `DeferredBeeperbzClient` and `Monolog/`.

- [ ] **Step 3: Run `git grep -nE "https?://" -- README.md CLAUDE.md CHANGELOG.md | grep -v example`.** Expected: only keepachangelog, semver and github.com/gupalo links. Then run `composer test`.

- [ ] **Step 4: Commit.** Run `git add README.md CHANGELOG.md CLAUDE.md` and then `git commit -m "Docs: async sending and Monolog handler (1.3)"`.
