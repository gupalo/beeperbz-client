<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\BeeperbzClient;
use Gupalo\BeeperbzClient\DeferredBeeperbzClient;
use Gupalo\BeeperbzClient\Exception\DeferredSendException;
use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;
use Gupalo\BeeperbzClient\Testing\InMemoryBeeperbzClient;
use Gupalo\BeeperbzClient\Testing\SentMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DeferredBeeperbzClientTest extends TestCase
{
    private const TOKEN = 'tXXXXXXXXX';
    private const WEIRD_TOKEN = 'a/b?c#d';

    private int $calls = 0;

    /** @var list<array{method: string, url: string, options: array<mixed>}> */
    private array $requests = [];

    /**
     * @param list<MockResponse>|null $responses
     */
    private function client(?array $responses = null): BeeperbzClient
    {
        $this->calls = 0;
        $this->requests = [];
        $queue = $responses ?? [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            ++$this->calls;
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($queue) ?? new MockResponse('ok');
        });

        return BeeperbzClient::create('https://beeperbz.example.com', null, $http);
    }

    public function testQueueSendsNothingUntilFlush(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client());

        $deferred->send(self::TOKEN, 'one');
        $deferred->sendRich(self::TOKEN, '*two*', InlineSyntax::Mrkdwn);
        $deferred->sendMessage('tYYYYYYYYY', Message::create()->header('three'));

        self::assertSame(0, $this->calls);
        self::assertCount(3, $deferred);

        $deferred->flush();

        self::assertSame(3, $this->calls);
        self::assertSame('https://beeperbz.example.com/bz/' . self::TOKEN, $this->requests[0]['url']);
        self::assertSame('https://beeperbz.example.com/bz/' . self::TOKEN, $this->requests[1]['url']);
        self::assertSame('https://beeperbz.example.com/bz/tYYYYYYYYY', $this->requests[2]['url']);
        self::assertStringContainsString('one', (string) json_encode($this->requests[0]['options']['body'] ?? $this->requests[0]['options']));
        self::assertStringContainsString('two', (string) json_encode($this->requests[1]['options']['body'] ?? $this->requests[1]['options']));
        self::assertStringContainsString('three', (string) json_encode($this->requests[2]['options']['body'] ?? $this->requests[2]['options']));
        self::assertCount(0, $deferred);
    }

    public function testRequestsOverlap(): void
    {
        $events = [];
        $this->calls = 0;
        $n = 0;
        $http = new MockHttpClient(function () use (&$events, &$n): MockResponse {
            $id = ++$n;
            $events[] = 'start:' . $id;

            return new MockResponse(
                (static function () use (&$events, $id) {
                    $events[] = 'read:' . $id;
                    yield 'ok';
                })(),
            );
        });
        $deferred = new DeferredBeeperbzClient(BeeperbzClient::create('https://beeperbz.example.com', null, $http));
        $deferred->send(self::TOKEN, 'a');
        $deferred->send(self::TOKEN, 'b');
        $deferred->send(self::TOKEN, 'c');

        $deferred->flush();

        self::assertSame(3, $n);
        $firstRead = array_search('read:1', $events, true);
        self::assertNotFalse($firstRead);
        foreach (['start:1', 'start:2', 'start:3'] as $start) {
            $pos = array_search($start, $events, true);
            self::assertNotFalse($pos);
            self::assertLessThan($firstRead, $pos, 'all requests must be issued before any is read: ' . implode(',', $events));
        }
    }

    public function testPartialFailureSendsAllAndThrowsAggregate(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client([
            new MockResponse('ok'),
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('ok'),
        ]));
        $deferred->send(self::TOKEN, 'a');
        $deferred->send(self::TOKEN, 'b');
        $deferred->send(self::TOKEN, 'c');

        try {
            $deferred->flush();
            self::fail('Expected DeferredSendException');
        } catch (DeferredSendException $e) {
            self::assertCount(1, $e->getFailures());
            self::assertInstanceOf(TransportException::class, $e->getFailures()[0]);
            self::assertSame('Beeperbz HTTP 500', $e->getFailures()[0]->getMessage());
            self::assertSame('1 deferred beeperbz send(s) failed; first: Beeperbz HTTP 500', $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        self::assertSame(3, $this->calls);
        self::assertCount(0, $deferred);

        $deferred->flush();
        self::assertSame(3, $this->calls);
    }

    public function testInvalidTokenSurfacesAtFlush(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client());
        $deferred->send('', 'x');
        $deferred->send(self::TOKEN, 'valid');

        try {
            $deferred->flush();
            self::fail('Expected DeferredSendException');
        } catch (DeferredSendException $e) {
            self::assertCount(1, $e->getFailures());
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getFailures()[0]);
        }

        self::assertSame(1, $this->calls);
    }

    public function testRequestThrowingTransportErrorIsRedactedInAggregate(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): never {
            throw new \Symfony\Component\HttpClient\Exception\TransportException(sprintf('Host "127.0.0.1" is blocked for "%s" a/b?c#d.', $url));
        });
        $deferred = new DeferredBeeperbzClient(BeeperbzClient::create('https://beeperbz.example.com', null, $http));
        $deferred->send(self::WEIRD_TOKEN, 'x');

        try {
            $deferred->flush();
            self::fail('Expected DeferredSendException');
        } catch (DeferredSendException $e) {
            self::assertInstanceOf(TransportException::class, $e->getFailures()[0]);
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $e->getMessage());
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $e->getMessage());
            self::assertStringContainsString('/bz/***', $e->getMessage());
        }
    }

    public function testFallsBackToSyncForOtherImplementations(): void
    {
        $inner = new InMemoryBeeperbzClient();
        $deferred = new DeferredBeeperbzClient($inner);
        $message = Message::create()->header('hi');

        $deferred->send(self::TOKEN, 'plain');
        $deferred->sendRich(self::TOKEN, '*rich*', InlineSyntax::Mrkdwn);
        $deferred->sendMessage(self::TOKEN, $message);
        self::assertSame([], $inner->getSent());

        $deferred->flush();

        /** @var list<SentMessage> $sent */
        $sent = $inner->getSent();
        self::assertCount(3, $sent);
        self::assertSame(SentMessage::SEND, $sent[0]->method);
        self::assertSame('plain', $sent[0]->text);
        self::assertSame(SentMessage::SEND_RICH, $sent[1]->method);
        self::assertSame('*rich*', $sent[1]->text);
        self::assertSame(InlineSyntax::Mrkdwn, $sent[1]->inline);
        self::assertSame(SentMessage::SEND_MESSAGE, $sent[2]->method);
        self::assertSame($message, $sent[2]->message);
    }

    public function testFallbackCollectsFailuresFromOtherImplementations(): void
    {
        $failing = new class () implements \Gupalo\BeeperbzClient\BeeperbzClientInterface {
            public int $n = 0;

            public function send(string $token, string $text): void
            {
                ++$this->n;
                throw new \RuntimeException('boom');
            }

            public function sendRich(string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
            {
                ++$this->n;
            }

            public function sendMessage(string $token, Message $message): void
            {
                ++$this->n;
            }
        };
        $deferred = new DeferredBeeperbzClient($failing);
        $deferred->send(self::TOKEN, 'a');
        $deferred->sendRich(self::TOKEN, 'b');

        $this->expectException(DeferredSendException::class);
        try {
            $deferred->flush();
        } finally {
            self::assertSame(2, $failing->n);
        }
    }

    public function testDestructorFlushesAndSwallows(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client([new MockResponse('', ['http_code' => 500])]));
        $deferred->send(self::TOKEN, 'a');

        unset($deferred);

        self::assertSame(1, $this->calls);
    }

    public function testRawViewsNeverExposeToken(): void
    {
        $deferred = new DeferredBeeperbzClient(new InMemoryBeeperbzClient());
        $deferred->send(self::WEIRD_TOKEN, 'x');

        ob_start();
        var_dump((array) $deferred);
        $outputs = [
            'var_dump array cast' => (string) ob_get_clean(),
            'print_r array cast' => print_r((array) $deferred, true),
            'var_export' => var_export($deferred, true),
        ];
        foreach ($outputs as $name => $out) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $out, $name);
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $out, $name);
        }

        $deferred->flush();
    }

    public function testResetFlushes(): void
    {
        $inner = new InMemoryBeeperbzClient();
        $deferred = new DeferredBeeperbzClient($inner);
        $deferred->send(self::TOKEN, 'x');

        $deferred->reset();

        self::assertCount(1, $inner->getSent());
        self::assertSame(self::TOKEN, $inner->getSent()[0]->token);
        self::assertCount(0, $deferred);
    }

    public function testResetSwallowsFailures(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client([new MockResponse('', ['http_code' => 500])]));
        $deferred->send(self::TOKEN, 'x');

        $deferred->reset();

        self::assertSame(1, $this->calls);
        self::assertCount(0, $deferred);
    }

    public function testDebugAndSerializeNeverExposeToken(): void
    {
        $deferred = new DeferredBeeperbzClient($this->client());
        $deferred->send(self::WEIRD_TOKEN, 'x');

        ob_start();
        var_dump($deferred);
        $dump = (string) ob_get_clean();
        $printed = print_r($deferred, true);

        foreach ([$dump, $printed] as $out) {
            self::assertStringNotContainsString(self::WEIRD_TOKEN, $out);
            self::assertStringNotContainsString('a%2Fb%3Fc%23d', $out);
        }

        try {
            serialize($deferred);
            self::fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            unserialize(sprintf('O:%d:"%s":0:{}', strlen(DeferredBeeperbzClient::class), DeferredBeeperbzClient::class));
            self::fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $deferred->flush();
    }
}
