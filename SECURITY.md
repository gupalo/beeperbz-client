# Security Policy

## Reporting a Vulnerability

If you believe you have found a security issue in `gupalo/beeperbz-client`, please report it
privately through a
[GitHub private security advisory](https://github.com/gupalo/beeperbz-client/security/advisories/new)
rather than opening a public issue. Include a description of the impact, steps to reproduce and the
version (tag or commit SHA) you tested.

## Scope

In scope: code in `src/` and the scripts in `examples/` to the extent they demonstrate unsafe usage.

Out of scope: vulnerabilities in upstream dependencies (`symfony/http-client`, `psr/log`) and issues
in the beeperbz server itself.

## Token handling

The token in `/bz/{token}` is a send credential. The client treats it as a secret:

- The token is redacted (both raw and URL-encoded) from every log record written by `HttpTransport`
  and every exception message, replaced with `***`. Symfony's own HTTP clients are outside this
  guarantee: `CurlHttpClient`/`NativeHttpClient` log `Request: "POST <url>"` at `info` and
  `RetryableHttpClient` logs `Try #n` records, both when given a logger. Use a client without a
  logger (`HttpClient::create()`), exclude the `http_client` Monolog channel, and do not give
  `RetryableHttpClient` a logger.
- Every `$token` parameter is marked `#[\SensitiveParameter]`, so the token does not appear in stack
  traces even when `zend.exception_ignore_args` is off.
- Exceptions carry no chain: `TransportException` has no `getPrevious()`, so no exception holds the
  raw request URL. For transport errors the message is `ShortClassName: <redacted message>`; status
  errors read `Beeperbz HTTP <status>` or the 429 rate-limit message and contain no upstream text.
- Request payloads the HTTP client rejects (invalid base URL, NAN or malformed UTF-8 in JSON) throw
  `\InvalidArgumentException` with a redacted message and no previous exception.
- Redirects are never followed (`max_redirects` is forced to 0), so the token is not forwarded to
  another host. Only 2xx counts as accepted; any other status, including 3xx, throws
  `TransportException`.
- The token is always sent in the URL path of a POST; message text goes in the body, never the URL.
- Tokens `''`, `.` and `..` are rejected with `\InvalidArgumentException` before any request.

## Hardening tips for users

- Message bodies are logged at `debug` level only (token-redacted). Do not enable debug logging in
  production if messages may contain sensitive data.
- Keep tokens outside the repository (env vars, secret manager). `.env.local` is gitignored.
