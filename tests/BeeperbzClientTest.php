<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests;

use Gupalo\BeeperbzClient\BeeperbzClient;
use Gupalo\BeeperbzClient\Exception\TransportException;
use Gupalo\BeeperbzClient\HttpTransport;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BeeperbzClientTest extends TestCase
{
    private const TOKEN = 'tXXXXXXXXX';

    public function testCreateUsesGivenHttpClientAndLogger(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('ok');
        });
        $spy = new SpyLogger();

        BeeperbzClient::create('https://beeperbz.example.com/', $spy, $http)->send(self::TOKEN, 'hello');

        self::assertSame('POST', $seen['method']);
        self::assertSame('https://beeperbz.example.com/bz/' . self::TOKEN, $seen['url']);
        self::assertNotSame([], $spy->records);
    }

    public function testCreateBuildsDefaultClientWithTimeout(): void
    {
        $client = BeeperbzClient::create('https://beeperbz.example.com');
        $transport = (new \ReflectionProperty(BeeperbzClient::class, 'transport'))->getValue($client);
        $http = (new \ReflectionProperty(HttpTransport::class, 'httpClient'))->getValue($transport);
        self::assertInstanceOf(\Symfony\Contracts\HttpClient\HttpClientInterface::class, $http);

        $options = (new \ReflectionProperty($http, 'defaultOptions'))->getValue($http);
        self::assertIsArray($options);
        self::assertSame(BeeperbzClient::DEFAULT_TIMEOUT, $options['timeout']);
    }

    public function testAsyncMethodsSendSamePayloadsAsSync(): void
    {
        $message = Message::create()->header('Hi');
        $pairs = [
            [fn (BeeperbzClient $c) => $c->send(self::TOKEN, 'hi'), fn (BeeperbzClient $c) => $c->sendAsync(self::TOKEN, 'hi')->wait()],
            [fn (BeeperbzClient $c) => $c->sendRich(self::TOKEN, '*x*', InlineSyntax::Markdown), fn (BeeperbzClient $c) => $c->sendRichAsync(self::TOKEN, '*x*', InlineSyntax::Markdown)->wait()],
            [fn (BeeperbzClient $c) => $c->sendMessage(self::TOKEN, $message), fn (BeeperbzClient $c) => $c->sendMessageAsync(self::TOKEN, $message)->wait()],
        ];

        foreach ($pairs as [$sync, $async]) {
            $syncSeen = [];
            $asyncSeen = [];
            $sync($this->client($syncSeen));
            $async($this->client($asyncSeen));

            self::assertSame($syncSeen['method'], $asyncSeen['method']);
            self::assertSame($syncSeen['url'], $asyncSeen['url']);
            self::assertSame($this->body($syncSeen), $this->body($asyncSeen));
        }
    }

    public function testSendPostsFormText(): void
    {
        $seen = [];
        $this->client($seen)->send(self::TOKEN, 'hello');

        self::assertSame(['text' => 'hello'], $this->form($seen));
        self::assertStringStartsWith('application/x-www-form-urlencoded', $this->contentType($seen));
    }

    public function testSendRichPostsFormatRich(): void
    {
        $seen = [];
        $this->client($seen)->sendRich(self::TOKEN, "# Hi\nA:: b");

        self::assertSame(['text' => "# Hi\nA:: b", 'format' => 'rich', 'inline' => 'markdown'], $this->form($seen));

        $this->client($seen)->sendRich(self::TOKEN, "# Hi\nA:: b", InlineSyntax::Mrkdwn);

        self::assertSame(['text' => "# Hi\nA:: b", 'format' => 'rich', 'inline' => 'mrkdwn'], $this->form($seen));
    }

    public function testSendMessagePostsJson(): void
    {
        $seen = [];
        $message = Message::create()->header('Hi');
        $this->client($seen)->sendMessage(self::TOKEN, $message);

        self::assertStringStartsWith('application/json', $this->contentType($seen));
        self::assertSame($message->toArray(), json_decode($seen['options']['body'], true));
    }

    public function testUnicodeTextSurvives(): void
    {
        $seen = [];
        $text = 'Привіт 🚀 & <b>';
        $this->client($seen)->send(self::TOKEN, $text);

        self::assertSame($text, $this->form($seen)['text']);
    }

    public function testSyncMethodsGoThroughOverriddenPost(): void
    {
        $transport = new class (new MockHttpClient(), 'https://beeperbz.example.com') extends HttpTransport {
            /** @var list<array{string, array<string, mixed>}> */
            public array $posts = [];

            public function post(#[\SensitiveParameter] string $token, array $options): void
            {
                $this->posts[] = [$token, $options];
            }
        };
        $client = new BeeperbzClient($transport);
        $message = Message::create()->header('Hi');

        $client->send(self::TOKEN, 'plain');
        $client->sendRich(self::TOKEN, '*x*', InlineSyntax::Mrkdwn);
        $client->sendMessage(self::TOKEN, $message);

        self::assertSame([
            [self::TOKEN, ['body' => ['text' => 'plain']]],
            [self::TOKEN, ['body' => ['text' => '*x*', 'format' => 'rich', 'inline' => 'mrkdwn']]],
            [self::TOKEN, ['json' => $message->toArray()]],
        ], $transport->posts);
    }

    private const SECRET = 'tSEC/RET?12#3';

    #[DataProvider('traceScenarioProvider')]
    public function testTokenIsAbsentFromStackTraceArguments(string $scenario, string $mode): void
    {
        $output = self::runTraceProbe($scenario, $mode, self::SECRET);

        self::assertStringContainsString('CLASS Gupalo\\BeeperbzClient\\Exception\\TransportException', $output);
        self::assertMatchesRegularExpression('/^ARGS [1-9]/m', $output, 'trace args must be collected for this test to mean anything');
        self::assertStringContainsString('SensitiveParameterValue', $output);
        self::assertStringNotContainsString(self::SECRET, $output);
        self::assertStringNotContainsString(rawurlencode(self::SECRET), $output);
    }

    /** @return iterable<string, array{string, string}> */
    public static function traceScenarioProvider(): iterable
    {
        foreach (['500', 'network', 'request'] as $scenario) {
            yield $scenario . ' sync' => [$scenario, 'sync'];
            yield $scenario . ' async' => [$scenario, 'async'];
        }
    }

    /**
     * Runs tests/Fixtures/trace-probe.php in a fresh PHP process and returns everything it printed.
     */
    public static function runTraceProbe(string $scenario, string $mode, string $token): string
    {
        $command = [PHP_BINARY, '-d', 'zend.exception_ignore_args=0', __DIR__ . '/Fixtures/trace-probe.php', $scenario, $mode, $token];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);

        return $output;
    }

    /** @param array<string, mixed> $seen */
    private function client(array &$seen): BeeperbzClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('ok');
        });

        return new BeeperbzClient(new HttpTransport($http, 'https://beeperbz.example.com'));
    }

    /**
     * @param array<string, mixed> $seen
     * @return array<int|string, mixed>
     */
    private function form(array $seen): array
    {
        parse_str($seen['options']['body'], $out);

        return $out;
    }

    /** @param array<string, mixed> $seen */
    private function contentType(array $seen): string
    {
        foreach ($seen['options']['headers'] as $header) {
            if (stripos($header, 'content-type:') === 0) {
                return trim(substr($header, 13));
            }
        }

        return '';
    }

    /** @param array<string, mixed> $seen */
    private function body(array $seen): string
    {
        $body = $seen['options']['body'];

        return is_string($body) ? $body : (string) json_encode($body);
    }
}
