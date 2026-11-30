<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\Exception\RateLimitedException;
use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\HttpTransport;
use Gupalo\BeeperbzClient\PendingSend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PendingSendTest extends TestCase
{
    private const TOKEN = 'tXXXXXXXXX';
    private const WEIRD_TOKEN = 'a/b?c#d';

    private int $calls = 0;

    public function testStartIssuesRequestWithoutReadingStatus(): void
    {
        $pending = $this->transport(new MockResponse('', ['http_code' => 500]))->start(self::TOKEN, []);

        self::assertInstanceOf(PendingSend::class, $pending);
        self::assertSame(1, $this->calls);
        self::assertFalse($pending->isDone());

        try {
            $pending->wait();
            self::fail('Expected exception');
        } catch (TransportException $e) {
            self::assertSame('Beeperbz HTTP 500', $e->getMessage());
        }
    }

    #[DataProvider('mappingProvider')]
    public function testWaitMapsLikePost(string $kind): void
    {
        $pending = $this->transport($this->response($kind))->start(self::WEIRD_TOKEN, []);

        switch ($kind) {
            case 'ok':
                $pending->wait();
                self::assertTrue($pending->isDone());

                return;
            case 'rate':
                $this->expectException(RateLimitedException::class);
                break;
            default:
                $this->expectException(TransportException::class);
        }

        try {
            $pending->wait();
        } catch (TransportException $e) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $e->getMessage());
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $e->getMessage());

            throw $e;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mappingProvider(): iterable
    {
        yield '200' => ['ok'];
        yield '429' => ['rate'];
        yield '500' => ['server'];
        yield 'network error' => ['network'];
    }

    public function testSecondWaitRethrowsSameInstanceWithoutNewRequestOrLog(): void
    {
        $spy = new SpyLogger();
        $pending = $this->transport($this->response('server'), $spy)->start(self::TOKEN, []);

        $e1 = $e2 = null;
        try {
            $pending->wait();
        } catch (TransportException $e) {
            $e1 = $e;
        }
        try {
            $pending->wait();
        } catch (TransportException $e) {
            $e2 = $e;
        }

        self::assertNotNull($e1);
        self::assertSame($e1, $e2);
        self::assertSame(1, $this->calls);
        self::assertCount(1, $this->warnings($spy));
    }

    public function testSecondWaitAfterSuccessReturns(): void
    {
        $pending = $this->transport($this->response('ok'))->start(self::TOKEN, []);

        $pending->wait();
        $pending->wait();

        self::assertTrue($pending->isDone());
        self::assertSame(1, $this->calls);
    }

    #[DataProvider('failureProvider')]
    public function testDestructorOfUnwaitedFailureLogsOnceAndDoesNotThrow(string $kind): void
    {
        $spy = new SpyLogger();
        $pending = $this->transport($this->response($kind), $spy)->start(self::TOKEN, []);

        unset($pending);

        self::assertCount(1, $this->warnings($spy));
    }

    /** @return iterable<string, array{string}> */
    public static function failureProvider(): iterable
    {
        yield '500' => ['server'];
        yield 'network error' => ['network'];
    }

    #[DataProvider('traceScenarioProvider')]
    public function testTokenIsAbsentFromStackTraceArgumentsOfWait(string $scenario): void
    {
        $output = BeeperbzClientTest::runTraceProbe($scenario, 'wait', 'tSEC/RET?12#3');

        self::assertStringContainsString('CLASS Gupalo\\BeeperbzClient\\Exception\\TransportException', $output);
        self::assertMatchesRegularExpression('/^ARGS [1-9]/m', $output);
        self::assertStringNotContainsString('tSEC/RET?12#3', $output);
        self::assertStringNotContainsString(rawurlencode('tSEC/RET?12#3'), $output);
    }

    /** @return iterable<string, array{string}> */
    public static function traceScenarioProvider(): iterable
    {
        yield '500' => ['500'];
        yield 'network error' => ['network'];
        yield 'request() throws' => ['request'];
    }

    public function testDebugAndSerializeNeverExposeToken(): void
    {
        $pending = $this->transport($this->response('ok'))->start(self::WEIRD_TOKEN, ['body' => ['text' => 'x']]);

        ob_start();
        var_dump($pending);
        $dump = (string) ob_get_clean();
        $printed = print_r($pending, true);

        foreach ([$dump, $printed] as $out) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $out);
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $out);
        }

        try {
            serialize($pending);
            self::fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $pending->wait();
    }

    public function testRawViewsOfUnwaitedSendNeverExposeToken(): void
    {
        $pending = $this->transport($this->response('ok'))->start(self::WEIRD_TOKEN, ['body' => ['text' => 'x']]);

        ob_start();
        var_dump((array) $pending);
        $outputs = [
            'var_dump array cast' => (string) ob_get_clean(),
            'print_r array cast' => print_r((array) $pending, true),
            'var_export' => var_export($pending, true),
        ];
        foreach ($outputs as $name => $out) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $out, $name);
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $out, $name);
        }

        $pending->wait();
    }

    public function testClosureIsReleasedAfterFirstWait(): void
    {
        $finish = new \ReflectionProperty(PendingSend::class, 'finish');
        $ok = $this->transport($this->response('ok'))->start(self::TOKEN, []);
        $failed = $this->transport($this->response('server'))->start(self::TOKEN, []);

        self::assertNotNull($finish->getValue($ok));
        $ok->wait();
        self::assertNull($finish->getValue($ok));

        try {
            $failed->wait();
        } catch (TransportException) {
        }
        self::assertNull($finish->getValue($failed));
    }

    public function testThrowExceptionOverrideAppliesToWaitAndPost(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
        $transport = new class ($http, 'https://beeperbz.example.com') extends HttpTransport {
            protected function throwException(int $status): never
            {
                throw new \DomainException('custom ' . $status);
            }
        };

        foreach ([fn () => $transport->start(self::TOKEN, [])->wait(), fn () => $transport->post(self::TOKEN, [])] as $call) {
            try {
                $call();
                self::fail('Expected DomainException');
            } catch (\DomainException $e) {
                self::assertSame('custom 503', $e->getMessage());
            }
        }
    }

    private function response(string $kind): MockResponse
    {
        return match ($kind) {
            'ok' => new MockResponse('ok'),
            'rate' => new MockResponse('', ['http_code' => 429]),
            'server' => new MockResponse('', ['http_code' => 500]),
            default => new MockResponse('', ['error' => 'Could not resolve host for "https://beeperbz.example.com/bz/a%2Fb%3Fc%23d" a/b?c#d']),
        };
    }

    private function transport(MockResponse $response, ?SpyLogger $logger = null): HttpTransport
    {
        $this->calls = 0;
        $http = new MockHttpClient(function () use ($response): MockResponse {
            ++$this->calls;

            return $response;
        });

        return new HttpTransport($http, 'https://beeperbz.example.com', $logger);
    }

    /** @return list<array{level: mixed, message: string, context: array<mixed>}> */
    private function warnings(SpyLogger $spy): array
    {
        return array_values(array_filter($spy->records, static fn (array $r): bool => $r['level'] === 'warning'));
    }
}
