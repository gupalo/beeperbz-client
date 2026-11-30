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
        }

        return new PendingSend(function () use ($response, $token, $logUrl): void {
            $this->finish($response, $token, $logUrl);
        });
    }

    private function finish(ResponseInterface $response, #[\SensitiveParameter] string $token, string $logUrl): void
    {
        try {
            $status = $response->getStatusCode();
        } catch (HttpClientInvalidArgument $e) {
            throw new InvalidArgumentException($this->redact($e->getMessage(), $token));
        } catch (HttpClientException $e) {
            $message = sprintf('%s: %s', (new ReflectionClass($e))->getShortName(), $this->redact($e->getMessage(), $token));
            $this->logger?->warning('Beeperbz transport error', [
                'method' => 'POST',
                'url' => $logUrl,
                'error' => $message,
            ]);
            throw new TransportException($message);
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
     * Map an HTTP error status to the matching typed exception and throw it.
     */
    protected function throwException(int $status): never
    {
        if ($status === 429) {
            throw new RateLimitedException('Beeperbz rate limit exceeded (HTTP 429)');
        }

        throw new TransportException(sprintf('Beeperbz HTTP %d', $status));
    }

    private function redact(string $s, string $token): string
    {
        if ($token === '') {
            return $s;
        }

        return str_replace([rawurlencode($token), $token], '***', $s);
    }

    private function redactDeep(mixed $value, string $token): mixed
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
