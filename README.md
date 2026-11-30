# beeperbz-client

PHP client for sending plain and rich messages through a beeperbz server's `/bz/{token}` endpoint.
The server delivers them to Slack (Block Kit) or Telegram (HTML + inline keyboard) depending on the
token; the client never knows which.

## Requirements

- PHP 8.4+
- `symfony/http-client` (^7.4 || ^8.0), `psr/log`

## Installation

```bash
composer require gupalo/beeperbz-client
```

## Usage

```php
use Gupalo\BeeperbzClient\BeeperbzClient;

$client = BeeperbzClient::create('https://beeperbz.example.com');
$token = 'tXXXXXXXXX';
```

`create($baseUrl, ?$logger = null, ?$httpClient = null)` builds the transport for you. Without
`$httpClient` it uses a Symfony client with a 15 s timeout (`BeeperbzClient::DEFAULT_TIMEOUT`), no
retries, and no logger of its own, so Symfony never logs the token URL. Pass your own client for
retries or other options, or wire it by hand:

```php
use Gupalo\BeeperbzClient\HttpTransport;
use Symfony\Component\HttpClient\HttpClient;

$client = new BeeperbzClient(new HttpTransport(HttpClient::create(['timeout' => 15]), 'https://beeperbz.example.com', $logger));
```

There is no default base URL. Every call is a POST; the text goes in the body, never in the URL.

### Plain text

Sent as-is (Slack mrkdwn / Telegram HTML pass through).

```php
$client->send($token, 'Deploy finished');
```

### Rich markup

`sendRich()` sends `format=rich`; the server parses the line syntax:

```php
$client->sendRich($token, <<<'RICH'
# Deploy finished
Service:: api
Version:: 1.4.2
---
All checks **green**
-# by CI
[Logs](https://example.com/logs){button}
[Rollback](https://example.com/rollback){button danger}
RICH);
```

| Line                                  | Result                              |
|---------------------------------------|-------------------------------------|
| `# Header`                            | header                              |
| `Key:: value`                         | field                               |
| `---`                                 | divider                             |
| `-# small text`                       | context                             |
| `![alt](https://img)`                 | image                               |
| `[Label](https://url){button}`        | link button (`primary` / `danger`)  |

Inline text uses standard Markdown (`**b**`, `*i*`, `~~s~~`, `` `c` ``, `[t](url)`). Pass
`InlineSyntax::Mrkdwn` as the third argument to use raw Slack mrkdwn instead.

The server only turns http(s) URLs without whitespace or control characters into buttons and images;
anything else is shown as `Label: url` text.

### JSON message builder

`Message` is an immutable fluent builder that serialises to the server's JSON block schema:

```php
use Gupalo\BeeperbzClient\Block\Button;
use Gupalo\BeeperbzClient\ButtonStyle;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;

$client->sendMessage($token, Message::create()
    ->header('Deploy finished')
    ->fields(['Service' => 'api', 'Version' => '1.4.2'])
    ->divider()
    ->section('All checks **green**')
    ->context('by CI')
    ->image('https://example.com/graph.png', 'graph')
    ->buttons(
        Button::link('Logs', 'https://example.com/logs'),
        Button::link('Open', 'https://example.com', ButtonStyle::Primary),
    )
    ->fallbackText('Deploy finished'));
```

Use `->inline(InlineSyntax::Mrkdwn)` to switch inline syntax.

## Testing your application

Type-hint `BeeperbzClientInterface` and swap in a double from `Gupalo\BeeperbzClient\Testing`:

- `NullBeeperbzClient` sends nothing. Also useful where notifications are switched off.
- `InMemoryBeeperbzClient` records every call; `getSent()` returns `SentMessage` objects
  (`method`, `token`, `text`, `inline`, `message`) in call order, and `reset()` clears them.

```php
use Gupalo\BeeperbzClient\Testing\InMemoryBeeperbzClient;
use Gupalo\BeeperbzClient\Testing\SentMessage;

$beeper = new InMemoryBeeperbzClient();
(new DeployNotifier($beeper))->notify('api');

$sent = $beeper->getSent();
self::assertCount(1, $sent);
self::assertSame(SentMessage::SEND_RICH, $sent[0]->method);
self::assertStringContainsString('# Deploy finished', (string) $sent[0]->text);
```

## Error handling

| Exception                              | When                                                       |
|----------------------------------------|------------------------------------------------------------|
| `Exception\RateLimitedException`       | HTTP 429 (server per-token rate limit)                     |
| `Exception\TransportException`         | network errors and any non-2xx response, including 3xx     |
| `Exception\BeeperbzException`          | base class of both (extends `\RuntimeException`)           |
| `\InvalidArgumentException`            | unusable token (`''`, `.`, `..`), invalid base URL, or a payload the HTTP client rejects (e.g. NAN or malformed UTF-8 in JSON) |

`RateLimitedException` extends `TransportException`. Redirects are never followed.

```php
use Gupalo\BeeperbzClient\Exception\BeeperbzException;
use Gupalo\BeeperbzClient\Exception\RateLimitedException;

try {
    $client->send($token, 'hello');
} catch (RateLimitedException) {
    // slow down
} catch (BeeperbzException $e) {
    // $e->getMessage() never contains the token
}
```

### Automatic retries

`HttpTransport` accepts any `HttpClientInterface`, so wrap it in `RetryableHttpClient` to retry
transient failures:

```php
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;

// The default strategy retries POST on 423, 425, 429, 502 and 503 only.
$http = new RetryableHttpClient(HttpClient::create(['timeout' => 15]), maxRetries: 3);
$transport = new HttpTransport($http, 'https://beeperbz.example.com');
```

With the default strategy a POST is retried only on 423, 425, 429, 502 and 503. Status 500, 504, 507
and 510 and transport errors (network failures, timeouts) are retried by default for idempotent
methods only, so they are not retried for POST.

POST is not idempotent: a retry after 502/503 may deliver the message twice, because the server may
have accepted it before the gateway failed. The same applies if you pass a custom strategy that
retries POST on 500/504 or on transport errors.

### Timeouts

An unknown token answers `ok` only after a random 3-5 s delay (anti-guessing). Do not set a timeout
below about 10 s.

## Logging

Pass any PSR-3 logger as the third `HttpTransport` argument.

- `debug`: redacted URL, request options (including the message body) and response status
- `warning`: redacted URL plus status or error message, when a request fails

Failures are logged at `warning`, not `error`, because every failure also throws: report it once,
where you catch the exception. Error-tracking handlers (e.g. Sentry's Monolog handler, which
captures `error` and above by default) then record one event per failure instead of two.

`HttpTransport` never writes the token: it is replaced with `***` (raw and URL-encoded) in every
record it logs and in every exception message. Message bodies appear only at `debug`, so do not
enable it in production if messages are sensitive.

This covers only records written by `HttpTransport`. The token is part of the request URL
(`/bz/{token}`), and Symfony's own HTTP clients log it when they have a logger: `CurlHttpClient` and
`NativeHttpClient` write `Request: "POST https://.../bz/<token>"` at `info`, and
`RetryableHttpClient` writes `Try #n ...` records. In Symfony applications the autowired client has
a logger and logs to the `http_client` channel. To keep the token out of logs:

- pass a client without a logger (`HttpClient::create()`), or
- exclude the `http_client` channel from your Monolog handlers, and
- do not give `RetryableHttpClient` a logger.

## Caveats

- "Accepted" is not "delivered". Delivery is asynchronous on the server; the client only learns that
  the request was accepted.
- An unknown or revoked token still returns `ok`, so the client cannot detect a bad token.
- Content limits (block counts, text and label lengths, Telegram message size) are clamped by the
  server, not by the client. See the beeperbz server's `doc/rich-messages.md` for the details.

## Development

```bash
composer install
composer test
composer phpstan
composer coverage-check   # CI gate: line coverage >= 50%
```

Smoke test: copy `.env.local.example` to `.env.local`, fill it in and run `php examples/send.php`.

## License

MIT
