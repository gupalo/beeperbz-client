<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

use Gupalo\BeeperbzClient\Exception\RateLimitedException;
use Gupalo\BeeperbzClient\Exception\TransportException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgument;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class HttpTransport
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options Symfony request options (body/json)
     */
    public function post(#[\SensitiveParameter] string $token, array $options): void
    {
        $this->start($token, $options)->wait();
    }

    /**
     * Issues the request and returns at once, without reading the status.
     *
     * @param array<string, mixed> $options Symfony request options (body/json)
     */
    public function start(#[\SensitiveParameter] string $token, array $options): PendingSend
    {
        if ($token === '' || $token === '.' || $token === '..') {
            throw new InvalidArgumentException('Beeperbz token is empty or a dot segment');
        }

        $url = rtrim($this->baseUrl, '/') . '/bz/' . rawurlencode($token);
        $logUrl = $this->redact($url, $token);

        $this->logger?->debug('Beeperbz request', [
            'method' => 'POST',
            'url' => $logUrl,
            'options' => $this->redactDeep($options, $token),
        ]);

        try {
            $response = $this->httpClient->request('POST', $url, array_merge($options, ['max_redirects' => 0]));
        } catch (HttpClientInvalidArgument $e) {
            // Unusable base URL or request payload (e.g. malformed UTF-8 or NAN in JSON); a caller bug, not a transport failure.
            throw new InvalidArgumentException($this->redact($e->getMessage(), $token));
        } catch (HttpClientException $e) {
            // Some clients fail inside request() itself (e.g. NoPrivateNetworkHttpClient, a throwing mock factory).
            $this->transportError($e, $token, $logUrl);
        }

        // The response's info holds the raw URL. Wrapped, neither it nor the token shows up in any dump of the
        // closure; it is static so it does not expose $this (the HTTP client) either.
        $secret = new \SensitiveParameterValue([$this, $response, $token]);

        return new PendingSend(static function () use ($secret, $logUrl): void {
            /** @var array{self, ResponseInterface, string} $value */
            $value = $secret->getValue();
            $value[0]->finish($value[1], $value[2], $logUrl);
        });
    }

    private function finish(
        #[\SensitiveParameter] ResponseInterface $response,
        #[\SensitiveParameter] string $token,
        string $logUrl,
    ): void {
        try {
            $status = $response->getStatusCode();
        } catch (HttpClientException $e) {
            $this->transportError($e, $token, $logUrl);
        }

        if ($status < 200 || $status >= 300) {
            $this->logger?->warning('Beeperbz error response', [
                'method' => 'POST',
                'url' => $logUrl,
                'status' => $status,
            ]);
            $this->throwException($status);
        }

        $this->logger?->debug('Beeperbz response', [
            'method' => 'POST',
            'url' => $logUrl,
            'status' => $status,
        ]);
    }

    /**
     * Logs one warning and throws a redacted TransportException. The original is not chained: its
     * message, and possibly its trace, carry the raw URL.
     */
    private function transportError(
        #[\SensitiveParameter] HttpClientException $e,
        #[\SensitiveParameter] string $token,
        string $logUrl,
    ): never {
        $message = sprintf('%s: %s', (new ReflectionClass($e))->getShortName(), $this->redact($e->getMessage(), $token));
        $this->logger?->warning('Beeperbz transport error', [
            'method' => 'POST',
            'url' => $logUrl,
            'error' => $message,
        ]);

        throw new TransportException($message);
    }

    /**
     * Map an HTTP error status to the matching typed exception and throw it.
     */
    protected function throwException(int $status): never
    {
        if ($status === 429) {
            throw new RateLimitedException('Beeperbz rate limit exceeded (HTTP 429)');
        }

        throw new TransportException(sprintf('Beeperbz HTTP %d', $status));
    }

    private function redact(string $s, #[\SensitiveParameter] string $token): string
    {
        if ($token === '') {
            return $s;
        }

        return str_replace([rawurlencode($token), $token], '***', $s);
    }

    private function redactDeep(mixed $value, #[\SensitiveParameter] string $token): mixed
    {
        if (is_string($value)) {
            return $this->redact($value, $token);
        }
        if (is_array($value)) {
            return array_map(fn (mixed $v): mixed => $this->redactDeep($v, $token), $value);
        }

        return $value;
    }
}
