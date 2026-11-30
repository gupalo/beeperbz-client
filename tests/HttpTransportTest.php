<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\Exception\RateLimitedException;
use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\HttpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpTransportTest extends TestCase
{
    private const BASE = 'https://beeperbz.example.com';
    private const TOKEN = 'tXXXXXXXXX';
    private const WEIRD_TOKEN = 'a/b?c#d';

    public function testPostsToTokenPath(): void
    {
        $seen = [];
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), self::BASE);

        $transport->post(self::TOKEN, ['body' => ['text' => 'hi']]);

        self::assertSame('POST', $seen['method']);
        self::assertSame('https://beeperbz.example.com/bz/tXXXXXXXXX', $seen['url']);
    }

    public function testBaseUrlWithPrefixAndTrailingSlash(): void
    {
        $seen = [];
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), 'https://beeperbz.example.com/prefix/');

        $transport->post(self::TOKEN, []);

        self::assertSame('https://beeperbz.example.com/prefix/bz/tXXXXXXXXX', $seen['url']);
    }

    public function testTokenIsRawUrlEncoded(): void
    {
        $seen = [];
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), self::BASE);

        $transport->post(self::WEIRD_TOKEN, []);

        self::assertStringEndsWith('/bz/a%2Fb%3Fc%23d', $seen['url']);
    }

    #[DataProvider('successProvider')]
    public function testAnyTwoXxIsAccepted(int $status, string $body): void
    {
        $seen = [];
        $transport = new HttpTransport(
            $this->client(new MockResponse($body, ['http_code' => $status]), $seen),
            self::BASE,
        );

        $transport->post(self::TOKEN, []);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function successProvider(): iterable
    {
        yield '200 ok' => [200, 'ok'];
        yield '200 empty' => [200, ''];
        yield '202 queued' => [202, 'queued'];
    }

    public function testRateLimitedMapsTo429(): void
    {
        $seen = [];
        $transport = new HttpTransport(
            $this->client(new MockResponse('', ['http_code' => 429]), $seen),
            self::BASE,
        );

        $this->expectException(RateLimitedException::class);
        $transport->post(self::TOKEN, []);
    }

    public function testServerErrorMapsToTransportException(): void
    {
        $seen = [];
        $transport = new HttpTransport(
            $this->client(new MockResponse('', ['http_code' => 500]), $seen),
            self::BASE,
        );

        try {
            $transport->post(self::TOKEN, []);
            self::fail('Expected exception');
        } catch (TransportException $e) {
            self::assertNotInstanceOf(RateLimitedException::class, $e);
            self::assertStringContainsString('500', $e->getMessage());
        }
    }

    public function testNetworkErrorIsWrappedAndRedacted(): void
    {
        $seen = [];
        $transport = new HttpTransport(
            $this->client($this->networkError(), $seen),
            self::BASE,
        );

        try {
            $transport->post(self::WEIRD_TOKEN, []);
            self::fail('Expected exception');
        } catch (TransportException $e) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $e->getMessage());
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testRequestThrowingTransportErrorIsMappedAndRedacted(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): never {
            throw new \Symfony\Component\HttpClient\Exception\TransportException(sprintf('Host "127.0.0.1" is blocked for "%s" a/b?c#d.', $url));
        });

        foreach (['post', 'start'] as $method) {
            $spy = new SpyLogger();
            $transport = new HttpTransport($http, self::BASE, $spy);
            try {
                $transport->{$method}(self::WEIRD_TOKEN, []);
                self::fail('Expected TransportException from ' . $method);
            } catch (TransportException $e) {
                self::assertNotInstanceOf(RateLimitedException::class, $e);
                self::assertSame('TransportException: Host "127.0.0.1" is blocked for "https://beeperbz.example.com/bz/***" ***.', $e->getMessage());
                self::assertNull($e->getPrevious());
            }

            $warnings = array_values(array_filter($spy->records, static fn (array $r): bool => $r['level'] === 'warning'));
            self::assertCount(1, $warnings);
            self::assertSame('Beeperbz transport error', $warnings[0]['message']);
            $encoded = (string) json_encode($spy->records);
            self::assertStringNotContainsString('a\\/b?c#d', $encoded);
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $encoded);
        }
    }

    public function testInvalidBaseUrlIsAnInvalidArgumentWithoutToken(): void
    {
        $seen = [];
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), 'https://');

        try {
            $transport->post('tSECRET123', []);
            self::fail('Expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('tSECRET123', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testNanInJsonIsAnInvalidArgumentWithoutToken(): void
    {
        $transport = new HttpTransport(new MockHttpClient(new MockResponse('ok')), self::BASE);

        try {
            $transport->post('tSECRET123', ['json' => ['value' => NAN]]);
            self::fail('Expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('tSECRET123', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testRedirectIsNotFollowedAndIsAnError(): void
    {
        $seen = [];
        $transport = new HttpTransport(
            $this->client(new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://evil.example.com/']]), $seen),
            self::BASE,
        );

        try {
            $transport->post(self::TOKEN, ['max_redirects' => 5]);
            self::fail('Expected exception');
        } catch (TransportException $e) {
            self::assertStringContainsString('302', $e->getMessage());
        }
        self::assertSame(0, $seen['options']['max_redirects']);
    }

    #[DataProvider('badTokenProvider')]
    public function testUnusableTokenIsRejected(string $token): void
    {
        $seen = [];
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), self::BASE);

        $this->expectException(\InvalidArgumentException::class);
        $transport->post($token, []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badTokenProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'dot' => ['.'];
        yield 'dotdot' => ['..'];
    }

    #[DataProvider('scenarioProvider')]
    public function testLogsNeverContainToken(string $scenario): void
    {
        $response = match ($scenario) {
            'success' => new MockResponse('ok'),
            '429' => new MockResponse('', ['http_code' => 429]),
            '500' => new MockResponse('', ['http_code' => 500]),
            default => $this->networkError(),
        };
        $seen = [];
        $spy = new SpyLogger();
        $transport = new HttpTransport($this->client($response, $seen), self::BASE, $spy);

        try {
            $transport->post(self::WEIRD_TOKEN, ['body' => ['text' => 'hello']]);
        } catch (TransportException) {
        }

        $encoded = (string) json_encode($spy->records);
        self::assertNotSame([], $spy->records);
        self::assertStringNotContainsString(self::WEIRD_TOKEN, $encoded);
        self::assertStringNotContainsString('a%2Fb%3Fc%23d', $encoded);
        self::assertStringNotContainsString('a\/b?c#d', $encoded);
        self::assertStringNotContainsString('a%2F', $encoded);
        self::assertStringContainsString('/bz/***', str_replace('\/', '/', $encoded));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scenarioProvider(): iterable
    {
        yield 'success' => ['success'];
        yield '429' => ['429'];
        yield '500' => ['500'];
        yield 'network error' => ['network'];
    }

    #[DataProvider('failureProvider')]
    public function testFailureLoggedAtWarningNotError(string $scenario): void
    {
        $response = match ($scenario) {
            '429' => new MockResponse('', ['http_code' => 429]),
            '500' => new MockResponse('', ['http_code' => 500]),
            default => $this->networkError(),
        };
        $seen = [];
        $spy = new SpyLogger();
        $transport = new HttpTransport($this->client($response, $seen), self::BASE, $spy);

        try {
            $transport->post(self::TOKEN, ['body' => ['text' => 'hello']]);
            self::fail('Expected TransportException');
        } catch (TransportException) {
        }

        $levels = array_column($spy->records, 'level');
        self::assertContains('warning', $levels);
        self::assertSame([], array_values(array_diff($levels, ['debug', 'warning'])));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failureProvider(): iterable
    {
        yield '429' => ['429'];
        yield '500' => ['500'];
        yield 'network error' => ['network'];
    }

    public function testBodyLoggedOnlyAtDebug(): void
    {
        $seen = [];
        $spy = new SpyLogger();
        $transport = new HttpTransport($this->client(new MockResponse('ok'), $seen), self::BASE, $spy);

        $transport->post(self::TOKEN, ['body' => ['text' => 'secret-text']]);

        $found = 0;
        foreach ($spy->records as $record) {
            if (str_contains((string) json_encode($record), 'secret-text')) {
                ++$found;
                self::assertSame('debug', $record['level']);
            }
        }
        self::assertGreaterThan(0, $found);
    }

    private function networkError(): MockResponse
    {
        return new MockResponse('', ['error' => 'Could not resolve host for "https://beeperbz.example.com/bz/a%2Fb%3Fc%23d" a/b?c#d']);
    }

    /**
     * @param array<string, mixed> $seen
     */
    private function client(MockResponse $response, array &$seen): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($response, &$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return $response;
        });
    }
}
