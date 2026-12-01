# beeperbz-client 1.5 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 1.5 adds three things. `Message::fromThrowable()` builds a message from an exception. The Monolog handler gets a spam guard: it groups repeated records in a batch and stays quiet about a repeat for a TTL, either in-process or through a PSR-16 cache. And `vendor/bin/beeperbz` sends messages from the command line.

**Architecture:** Shared text sanitising moves into an `@internal` `Internal\Text` helper. Both the handler and `fromThrowable` use it. The handler's buffer becomes a list of groups, each keyed by channel, level, message template and exception origin. A private `DedupeStore` abstraction wraps either a PSR-16 cache or an in-process array. The CLI logic lives in the testable `Cli\Application`, and `bin/beeperbz` is a thin wrapper around it.

**Tech Stack:** PHP 8.4, symfony/http-client, Monolog 3 (dev and suggest), psr/simple-cache 3 (dev and suggest), PHPUnit 13, PHPStan level 8.

**Spec:** `.claude/superpowers/specs/2026-12-01-spam-guard-throwable-cli-design.md`. Read the whole file, including "Settled after the builder check".

## Global Constraints

- `declare(strict_types=1)` in every PHP file. Namespace `Gupalo\BeeperbzClient`, tests `Gupalo\BeeperbzClient\Tests`.
- Public repo: placeholders only (`https://beeperbz.example.com`, `tXXXXXXXXX`).
- The token never appears in clear text in a log record, exception message, CLI output, `var_dump`/`print_r`/`var_export` output, serialized form or cache key.
- No changes to `BeeperbzClientInterface`. Existing constructor parameters keep their order, and new ones go at the end with defaults.
- `psr/simple-cache` `^3.0` goes in `require-dev` and `suggest` only, and only `src/Monolog/` may reference it. Monolog is referenced only in `src/Monolog/`.
- Lines are capped at 500 chars with `…`, and headers at 150 chars. All external text goes through `mb_scrub(..., 'UTF-8')`. Triple backticks inside fenced blocks become `'''`.
- `composer test`, `composer phpstan` and `composer coverage-check` must pass before each commit. Run piped commands with `set -o pipefail`.
- Work on `main`. Do not create branches or worktrees. Every commit message ends with `Claude-Session: https://claude.ai/code/session_01Xzdukbad6vjANDeMgDc4Pn`.
- Avoid `assertSame([], $x->method())` on a method that is called again later. Use `assertCount(0, ...)` instead, because PHPStan narrows the result to `array{}`.

## Review Focus

1. A cache that throws on get/set, or returns a non-array or an array with the wrong shape, must still send the alert and must not throw (test in Task 2).
2. Records whose datetime is earlier than the stored `sentAt` must be sent (treated as expired), not suppressed (Task 2).
3. Two records with the same template but different exception file:line must form separate groups and must not suppress each other (Task 2).
4. CLI stdin containing invalid UTF-8, or only whitespace: whitespace-only means exit 2, and invalid UTF-8 is passed through unchanged, since the server validates (Task 3).
5. A CLI send failure must print to stderr a message that does not contain the token. `--help` output must not contain a token taken from the env (Task 3).

---

### Task 1: `Internal\Text` + `Message::fromThrowable()`

**Files:**
- Create: `src/Internal/Text.php`
- Modify: `src/Message.php`, `src/Monolog/BeeperbzHandler.php`. In the handler, replace `clean()`/`cap()` and the fence guard with `Text`, with no change in behaviour.
- Test: `tests/MessageFromThrowableTest.php`, `tests/Internal/TextTest.php`

**Interfaces:**
- Produces: `@internal final class Internal\Text` with these static methods:
  - `clean(string): string`, which applies mb_scrub.
  - `cap(string $s, int $max = 500): string`, which mb-truncates to `$max-1` chars plus `…`.
  - `header(string $s): string`, which runs clean, collapses whitespace runs to one space, trims, and keeps at most 150 chars via mb_substr.
  - `fence(string $body): string`, which returns "```\n" . str_replace('```', "'''", $body) . "\n```".
- Produces: `Message::fromThrowable(\Throwable $e, ?string $title = null): Message`.

- [ ] **Step 1: Failing tests.** In `MessageFromThrowableTest`, use `$a = Message::fromThrowable($e)->toArray()` and assert:
  - `testHeaderAndFields`: `$e = new \RuntimeException('conn refused', 42)`.
    - The header block text is `'RuntimeException: conn refused'`, and `text` (the fallback) is equal to it.
    - The fields items are `['Exception' => 'RuntimeException', 'Location' => __FILE__ . ':' . <line>, 'Code' => 42]`.
  - `testZeroCodeOmitted`: when code is 0, there is no `Code` key.
  - `testTitleOverridesHeader`: the header is `'Prod'`.
  - `testSectionHasFullMessageThenTrace`:
    - Message `"line1\nline2 " . str_repeat('x', 300)`.
    - The section text starts with "```\nline1\nline2 " and ends with "\n```".
    - It contains `'#0 '`, and the header is ≤150 chars with no newline.
  - `testTraceCappedAt15Frames`:
    - The exception is thrown 20 calls deep, using a recursive closure.
    - The section has exactly 15 lines matching `/^#\d+ /m`.
    - It contains `/… \d+ more frames/`.
  - `testPreviousChainUpTo3AndEscaped`:
    - Chain of 5: `new \LogicException('a*b', 0, $prev...)`.
    - Exactly 3 context blocks, the first being `'Caused by: ' . Markup::escape('LogicException: a*b at ' . file . ':' . line)`.
  - `testFenceGuardAndInvalidUtf8`:
    - Message "a```b \xff".
    - The section contains `a'''b`.
    - `json_encode($a, JSON_THROW_ON_ERROR)` succeeds.
  - `TextTest`: one test per method, covering cap boundaries at exactly 500 and at 501.
- [ ] **Step 2:** Run `vendor/bin/phpunit tests/MessageFromThrowableTest.php`. It should FAIL because the method is undefined.
- [ ] **Step 3: Implement.** Section layout: `Text::fence(implode("\n", array_map(Text::cap(...), [message lines..., '', trace lines (max 15), '… N more frames' if cut])))`. The header uses the short class name (after the last `\`). The Location field uses the full path.
- [ ] **Step 4:** Refactor the handler onto `Text`. The existing `tests/Monolog/BeeperbzHandlerTest.php` must pass unchanged.
- [ ] **Step 5:** Run `composer test && composer phpstan && composer coverage-check`, all with PASS.
- [ ] **Step 6:** Commit: `Add Message::fromThrowable() and shared Internal\Text helpers`.

### Task 2: Handler spam guard

**Files:**
- Modify: `src/Monolog/BeeperbzHandler.php`, `composer.json` (add `psr/simple-cache: ^3.0` to require-dev and suggest; run `composer update psr/simple-cache`).
- Create: `src/Monolog/DedupeStore.php` (`@internal`), holding the PSR-16 adapter and the array store.
- Test: `tests/Monolog/BeeperbzHandlerDedupeTest.php`, plus a tiny in-test PSR-16 array cache and a throwing PSR-16 cache.

**Interfaces:**
- Consumes: `Internal\Text` (Task 1).
- Produces: the new trailing constructor params `?\Psr\SimpleCache\CacheInterface $cache = null, int $dedupeTtl = 300`. Their behaviour is exactly as in spec §1 and the "Settled" section:
  - The key is `channel|LEVEL|template|ExcClass|file:line`.
  - The cache key is `'beeperbz.' . hash('sha256', $token . "\0" . $key)`.
  - Entries are `['sentAt' => int, 'suppressed' => int]`, stored with TTL `max($dedupeTtl * 2, 3600)`.
  - The in-process store holds at most 1000 keys and evicts the oldest.
- `DedupeStore` shape: `get(string $key): ?array{sentAt:int, suppressed:int}` and `set(string $key, array $entry, int $ttl): void`. Both swallow `\Throwable`, and `get` returns null for a malformed entry. The `ArrayDedupeStore` and `Psr16DedupeStore` implementations can live in one file or two; that is your call.

- [ ] **Step 1: Failing tests** (records are built with explicit datetimes, using `InMemoryBeeperbzClient`):
  - `testIdenticalRecordsGroupedWithCount`: the same template is logged 3 times with different `{id}` context.
    - The section has one line, ending ` (×3)`.
    - `Records` is 3.
  - `testDifferentExceptionLocationNotGrouped`: same template, two exceptions created on different lines. Expect two lines.
  - `testMaxRecordsCapsGroups`: `maxRecords: 2` with 3 distinct templates. Expect 2 lines and `+1 more`.
  - `testSuppressedWithinTtlInProcess`:
    - Flush at 10:00:00, then the same record at 10:02:00, then flush. Only one message is sent in total.
    - Then the record at 10:06:00, then flush. The second message's line contains ` (+1 repeats suppressed)`.
  - `testPartialSuppressionBuildsFromSentGroupsOnly`:
    - A was already sent. Next flush has A (Critical) and B (Error).
    - The header is from B, Level is `ERROR`, `Records` is 1, and A appears nowhere.
  - `testDedupeTtlZeroDisables`: two flushes of the same record send two messages.
  - `testSharedPsr16CacheAcrossHandlers`:
    - Two handler instances share one array cache. The second one suppresses.
    - A third handler with a different token over the same cache does not suppress.
    - No cache key contains the token.
  - `testBackdatedRecordIsSent`: sent at 10:00, next record at 09:59. It is sent.
  - `testThrowingAndGarbageCacheFailOpen`:
    - A cache whose get/set throw: a message is sent and nothing throws.
    - A cache returning `'junk'`: a message is sent.
  - `testFailedSendDoesNotStartWindow`:
    - The first send throws (CallbackClient). The same record at +1 min is sent, so 2 calls are made.
    - Reuse `CallbackClient` from `BeeperbzHandlerTest`, or move it to `tests/Monolog/CallbackClient.php`.
  - `testArrayStoreEvictsBeyond1000`: 1001 distinct keys, then the first key is sent again (not suppressed). Using the store class directly is fine.
- [ ] **Step 2:** Run `vendor/bin/phpunit tests/Monolog`. The new tests should FAIL.
- [ ] **Step 3: Implement.**
  - Capture `$record->message` as the template before interpolation.
  - Grouping is done in `handle()`.
  - Suppression is done in `flush()`, before building the message.
  - Write back `suppressed` for dropped groups. Reset entries only after `sendMessage()` returns.
  - "Now" is a group's last datetime `getTimestamp()`.
  - `__debugInfo` is unchanged apart from staying token-free.
- [ ] **Step 4:** Run `composer test && composer phpstan && composer coverage-check`, all with PASS. All existing handler tests must pass unchanged.
- [ ] **Step 5:** Commit: `Monolog handler: group repeats and suppress them for a TTL (optional PSR-16)`.

### Task 3: CLI

**Files:**
- Create: `src/Cli/Application.php`, `bin/beeperbz` (shebang `#!/usr/bin/env php`, chmod +x).
- Modify: `composer.json` (`"bin": ["bin/beeperbz"]`), `phpstan.neon` (make sure `bin/beeperbz` is analysed; list the file explicitly if the `bin` dir entry skips extensionless files).
- Test: `tests/Cli/ApplicationTest.php`.

**Interfaces:**
- Produces: `final class Cli\Application` with `public function run(list<string> $argv, array<string,string> $env, resource $stdin, resource $stdout, resource $stderr, ?HttpClientInterface $http = null): int`. `$argv[0]` is the program name.
- The rest is in spec §3 and "Settled", covering the env vars, flags, stdin, exit codes 0/1/2, and the `--timeout` validation.

- [ ] **Step 1: Failing tests.**
  - Use a `MockHttpClient` whose callback captures the method, URL and body.
  - Streams are `fopen('php://memory', 'w+')`.
  - Env is `['BEEPERBZ_URL' => 'https://beeperbz.example.com', 'BEEPERBZ_TOKEN' => 'tXXXXXXXXX']`.

  Tests:
  - `testSendsArgsAsPlainText`:
    - Args `['beeperbz', 'deploy', 'done']`. Exit 0.
    - The URL ends `/bz/tXXXXXXXXX`, and the body matches what `send()` sends for `'deploy done'`. Check `BeeperbzClient::textOptions` for the exact shape.
  - `testReadsStdinWhenNoArgsOrDash`: both forms send the stdin text.
  - `testRichAndMrkdwn`: `--rich` sends `format=rich`. `--mrkdwn` sends rich with `inline=mrkdwn`.
  - `testFlagsOverrideEnv`: `--url=…`/`--token=tYYYYYYYYY` win over env.
  - `testMissingConfigIsUsageError`: no env and no flags gives exit 2, and stderr contains `BEEPERBZ_TOKEN`.
  - `testEmptyOrWhitespaceTextIsUsageError`: exit 2, and no request is made.
  - `testUnknownFlagAndBadTimeoutAreUsageErrors`: `--nope`, `--timeout=0` and `--timeout=abc` all exit 2.
  - `testSendFailureExits1WithoutToken`:
    - The mock returns 500. Exit 1.
    - stderr is non-empty and contains neither `tXXXXXXXXX` nor its rawurlencoded form.
  - `testHelpExits0AndHidesToken`: `--help` exits 0, and stdout does not contain the env token.
  - `testInvalidUtf8StdinPassesThrough`: stdin `"bad \xff"` exits 0 and a request is made.
- [ ] **Step 2:** Run `vendor/bin/phpunit tests/Cli`. It should FAIL.
- [ ] **Step 3: Implement.**
  - Parse args by hand. Both `--flag=value` and `--flag value` are accepted for url/token/timeout.
  - With `--timeout` and no `$http`, use `HttpClient::create(['timeout' => (float) $t])`.
  - Catch `BeeperbzException`, then exit 1. `\InvalidArgumentException` from the transport (a bad URL) exits 2.
  - The bin wrapper looks for the autoloader at `__DIR__.'/../vendor/autoload.php'` (repo) and `__DIR__.'/../../../autoload.php'` (installed). It then runs `exit((new Application())->run($argv, getenv(), STDIN, STDOUT, STDERR));`.
- [ ] **Step 4:** Run `composer test && composer phpstan && composer coverage-check`, all with PASS. Then smoke-test the bin wrapper: `BEEPERBZ_URL= BEEPERBZ_TOKEN= bin/beeperbz x; echo $?` should print usage and `2`. `bin/beeperbz --help` should exit 0.
- [ ] **Step 5:** Commit: `Add vendor/bin/beeperbz CLI`.

### Task 4: Docs and release prep

**Files:**
- Modify: `README.md`, `CHANGELOG.md`, `CLAUDE.md`.

- [ ] **Step 1:** README:
  - Add a "Spam guard" subsection under the Monolog handler. Cover the grouping, the TTL, `dedupeTtl: 0`, PSR-16 cache wiring (a Symfony `cache.app` example), the approximate counts across processes, the fact that a deferred client counts a queued send as sent, and that suppressed counts are reported on the next send.
  - Add an "Exception alerts" section with a `fromThrowable` example.
  - Add a "Command line" section with env vars, flags, a stdin piping example and the exit codes.
  - All examples use placeholders only.
- [ ] **Step 2:** CHANGELOG `## 1.5` lists the three additions. CLAUDE.md architecture gets lines for `Internal\Text`, `Cli\Application` + `bin/beeperbz`, and the handler dedupe / psr/simple-cache note.
- [ ] **Step 3:** Run `composer test && composer phpstan`, both with PASS.
- [ ] **Step 4:** Commit: `Docs: spam guard, exception alerts and CLI (1.5)`.
