# beeperbz-client 1.3: async sends and Monolog handler

Approved 2026-11-30.

## Intent

Two additions for the Symfony apps already using the client (three in production):

1. **Async sends.** A send is a synchronous POST today. A slow server, or the 3–5 s delay the
   server adds for unknown tokens, blocks the caller's request or job. Apps should be able to
   start sends and check them later, or queue them and send everything after the response has
   gone to the user.
2. **Monolog handler.** Apps should be able to send chat alerts from their logs with one handler,
   instead of writing a facade call at each error site.

## Goals

- `PendingSend`: a started request that is checked with `wait()`.
- `BeeperbzClient::sendAsync()`, `sendRichAsync()` and `sendMessageAsync()` return a `PendingSend`.
- `DeferredBeeperbzClient`: implements `BeeperbzClientInterface`; `send*()` queues, and `flush()`
  sends the whole queue concurrently.
- `Monolog\BeeperbzHandler`: buffers records at or above a level, and sends one summary message
  per request or job.
- Same invariants as 1.2: the token never appears in a log record, exception message,
  `var_dump` output or serialized form; redirects are never followed; only 2xx is accepted.

## Non-goals

- Changing `BeeperbzClientInterface` (that would be a 2.0 break for anyone implementing it).
- A Symfony bundle; the README shows the `kernel.terminate` listener wiring instead.
- Retries, backoff or client-side rate limiting.
- An async variant of the test doubles. `DeferredBeeperbzClient` can wrap a double, because it
  only needs `BeeperbzClientInterface`.

## Anti-goals

- A logging handler that can break the app: a failed alert must never throw into the app or log
  about itself (no recursion).
- A send that disappears with no trace: a `PendingSend` that is never waited on is still checked,
  and a failure is logged.

## Constraints

- PHP >= 8.4; `symfony/http-client` `^7.4 || ^8.0`; `psr/log` `^3.0`.
- `monolog/monolog` `^3.0` stays in `require-dev` and is added to `suggest`. Only
  `src/Monolog/` uses it; nothing else in `src/` may reference Monolog.
- PHPStan level 8, PHPUnit 13, coverage gate 50%, and CI on 8.4/8.5 with highest and lowest
  dependencies.
- The changes are additive, so they ship as 1.3.

## Approaches (asked and chosen)

- Async shape: (a) a deferred client plus `flush()`; (b) send now with a handle checked later;
  (c) both. **Chosen: both.** `PendingSend` is the primitive, and `DeferredBeeperbzClient` is
  built on it.
- Monolog dependency: optional in this package, a hard requirement, or a separate package.
  **Chosen: optional, in this package.**
- Handler under load or outage: (a) buffer and swallow; (b) send per record and swallow;
  (c) send per record and throw. **Chosen: buffer and swallow.**

## Design

### HttpTransport

- New `start(#[\SensitiveParameter] string $token, array $options): PendingSend`. It validates the
  token, builds the URL, logs the debug request and calls `request()`. It returns at once, without
  reading the status.
- `post()` becomes `start(...)->wait()`. Behaviour, messages and log records stay as in 1.2.
- The status and error mapping, the logging and the redaction that now follow `request()` move to
  where `PendingSend::wait()` can use them, so the sync and async paths share one implementation.
  The `protected throwException(int $status): never` hook still controls the exception that is
  thrown.
- `start()` maps Symfony's `InvalidArgumentException` (bad base URL, bad JSON payload) to
  `\InvalidArgumentException`, as `post()` does. It throws before any `PendingSend` exists.

### PendingSend (`Gupalo\BeeperbzClient\PendingSend`, final)

- Created only by `HttpTransport` (`@internal` constructor). It holds the Symfony response, the
  transport and the token.
- `wait(): void` reads the status. It returns on 2xx; otherwise it throws `RateLimitedException`,
  `TransportException` or `\InvalidArgumentException`, exactly as `post()` does, and writes the
  `warning` record once. It is idempotent: later calls return, or rethrow the same exception
  instance, without another request and without logging again.
- `isDone(): bool` is true once `wait()` has run.
- `__destruct()`: if `wait()` was never called, it calls `wait()` and swallows the exception. The
  `warning` record comes from `wait()` itself, so each failure is logged exactly once. A destructor
  never throws. A `PendingSend` must
  always read the status, because Symfony's own response destructor throws on unchecked
  3xx–5xx responses.
- Token hygiene: `__debugInfo()` hides the token and the response; `__serialize()` and
  `__unserialize()` throw `\LogicException`.

### BeeperbzClient

- Adds `sendAsync()`, `sendRichAsync()` and `sendMessageAsync()`. They take the same parameters as
  the sync methods (`#[\SensitiveParameter]` on the token), build the same payloads, and return
  `PendingSend`. The sync methods become `…Async(...)->wait()`.
- The new methods live on the class only, not on the interface.

### DeferredBeeperbzClient (`Gupalo\BeeperbzClient\DeferredBeeperbzClient`, final)

- `__construct(BeeperbzClientInterface $client)`. It has no logger of its own: transport failures
  are already logged once by the transport.
- `send()`, `sendRich()` and `sendMessage()` queue the call (method plus arguments) and send
  nothing.
- `flush(): void` takes the queue and clears it first, so a re-entrant or failing flush cannot
  send twice.
  - If the inner client is a `BeeperbzClient`, it starts every queued send with `…Async()` and
    then waits on each in queue order. The requests overlap, so the total time is roughly that
    of the slowest send.
  - For any other implementation (a test double, an app decorator) it calls the sync methods in
    order.
  - It collects every failure (any `\Throwable`, including an `\InvalidArgumentException` for a
    bad token or payload, which therefore shows up at flush time rather than at queue time) and
    keeps going. After all sends it throws one `DeferredSendException` (extends
    `BeeperbzException`, not `TransportException`, because it can hold non-transport failures) if
    any failed. The exception's message gives the failure count and the first failure's message.
    `getFailures(): list<\Throwable>` returns the original exceptions; transport ones are already
    redacted. No previous exception is chained.
- `count(): int` returns the number of queued sends.
- `__destruct()` flushes whatever is left and swallows `DeferredSendException`. Transport failures
  have already been logged by the transport, and nothing is logged twice. Apps should still call
  `flush()` explicitly; the README says so.
- Token hygiene: the same `__debugInfo` and serialization guard as `PendingSend`, because the
  queue holds tokens.

### Monolog\BeeperbzHandler (`Gupalo\BeeperbzClient\Monolog\BeeperbzHandler`)

- Extends Monolog's `AbstractHandler` and implements `ResettableInterface` (from Monolog).
- Constructor parameters:
  - `BeeperbzClientInterface $client`
  - `#[\SensitiveParameter] string $token`
  - `int|string|Level $level = Level::Error`
  - `bool $bubble = true`
  - `int $maxRecords = 10`
  - `?string $title = null`
- `handle()`: records below `$level` are ignored. Others are buffered and the method returns
  `false === $bubble`. The buffer keeps the first `$maxRecords` records and counts the rest.
- Sending: `flush()` sends the buffer (if not empty) as one `Message`. `close()` and `reset()` call
  `flush()`; Monolog calls `reset()` between requests and Messenger jobs in long-running workers,
  and `close()` at shutdown.
- Escaping: the server has no escape syntax yet (planned for 1.4), and log text routinely contains
  `_`, `*`, backticks and `<>`. Record text therefore goes into a fenced code block, which the server
  keeps verbatim on every target. Any "```" inside a record is replaced with "'''" so it cannot
  close the fence. The header is trimmed text; the server converts headers to plain text.
- Message layout. The exact wording is the builder's call within these elements:
  - header: `$title` if given, else `{highest level name}: {first record message}`, trimmed to
    150 characters;
  - fields: `Channel` (the first record's channel), `Level` (the highest level), `Records` (the
    total, including dropped records);
  - one section holding a fenced code block: one line per kept record (time `H:i:s`, level,
    message), plus the exception class and message when `context['exception']` is a
    `\Throwable`;
  - a context line `+N more` when records were dropped;
  - `fallbackText`: the header text.
- Failure handling: the send is wrapped in `try`/`catch (\Throwable)`. A failure is swallowed:
  not rethrown, and not logged through any logger. A re-entrancy flag drops records that arrive
  while a send is in progress, in case the client's logger feeds back into the same Monolog
  stack.
- Token hygiene: `__debugInfo` hides the token, and serialization throws.

- Client choice: the README recommends a plain (sync) `BeeperbzClient` for the handler. With a
  `DeferredBeeperbzClient`, the handler's send only queues, and a failure surfaces at that client's
  `flush()` instead of being swallowed by the handler.

### Docs

- README: a new "Async sending" section covering `PendingSend`, `DeferredBeeperbzClient` and the
  `kernel.terminate` listener snippet. A new "Monolog handler" section covers construction,
  Symfony `monolog.yaml` service wiring, and the buffer and swallow behaviour.
- CHANGELOG `[1.3]`, CLAUDE.md architecture lines, and `suggest` in `composer.json`.

## Tests (what must be proven)

- `PendingSend`:
  - `wait()` maps 2xx, 429, 500 and network errors exactly like `post()`;
  - a second `wait()` makes no second request and gives the same result;
  - the destructor of an unwaited failing send logs exactly one `warning` and does not throw;
  - a second `wait()` after a failure rethrows the same instance and logs nothing more;
  - `var_dump()` / `print_r()` output and `serialize()` never expose the token.
- `HttpTransport::start()` returns before the response status is read. With `MockHttpClient`,
  prove that the request was issued and that the status is consumed only in `wait()`.
- `BeeperbzClient` async methods send the same payloads as the sync ones.
- `DeferredBeeperbzClient`:
  - queueing sends nothing;
  - `flush()` sends everything in order and empties the queue;
  - with one failing and two succeeding sends, both successes go out and `DeferredSendException`
    is thrown with `getFailures()` count 1;
  - an invalid token queued is reported as an `\InvalidArgumentException` in `getFailures()`;
  - sends overlap: with `MockHttpClient`, each `MockResponse` is started before any is waited on;
  - it falls back to sync calls for a non-`BeeperbzClient` (`InMemoryBeeperbzClient`);
  - the destructor flushes and swallows;
  - no token appears in debug or serialized output.
- `BeeperbzHandler`:
  - nothing is sent until `flush()`, `close()` or `reset()`;
  - one message is sent per flush, with the expected header, fields and fenced record block (via
    `InMemoryBeeperbzClient`);
  - "```" inside a record message cannot close the fence;
  - records below the level are ignored;
  - `maxRecords` with `+N more`;
  - a throwing client is swallowed;
  - re-entrant records during a send are dropped;
  - the buffer is empty after a flush.
- Existing redaction tests keep passing unchanged.

## Left to the builder

- File layout for the shared response-handling code.
- Exact message wording, and section formatting details within the layout above.
- Whether `PendingSend` keeps the transport, or a closure, to reach the logger and hooks.
