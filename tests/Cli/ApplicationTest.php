<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Cli;

use Gupalo\BeeperbzClient\Cli\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ApplicationTest extends TestCase
{
    private const array ENV = ['BEEPERBZ_URL' => 'https://beeperbz.example.com', 'BEEPERBZ_TOKEN' => 'tXXXXXXXXX'];

    /** @var list<array{method: string, url: string, body: string}> */
    private array $requests = [];

    /**
     * @param list<string>          $argv
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function invoke(array $argv, array $env = self::ENV, string $stdin = '', int $status = 200): array
    {
        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($status): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => (string)($options['body'] ?? '')];

            return new MockResponse('', ['http_code' => $status]);
        });

        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $stdin);
        rewind($in);

        $code = (new Application())->run($argv, $env, $in, $out, $err, $http);

        rewind($out);
        rewind($err);

        return [$code, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testSendsArgsAsPlainText(): void
    {
        [$code] = $this->invoke(['beeperbz', 'deploy', 'done']);

        self::assertSame(0, $code);
        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertStringEndsWith('/bz/tXXXXXXXXX', $this->requests[0]['url']);
        self::assertSame(http_build_query(['text' => 'deploy done']), $this->requests[0]['body']);
    }

    public function testReadsStdinWhenNoArgsOrDash(): void
    {
        foreach ([['beeperbz'], ['beeperbz', '-']] as $argv) {
            [$code] = $this->invoke($argv, self::ENV, "from stdin\n");
            self::assertSame(0, $code);
            self::assertSame(http_build_query(['text' => 'from stdin']), $this->requests[0]['body']);
        }
    }

    public function testRichAndMrkdwn(): void
    {
        [$code] = $this->invoke(['beeperbz', '--rich', 'hi']);
        self::assertSame(0, $code);
        self::assertSame(http_build_query(['text' => 'hi', 'format' => 'rich', 'inline' => 'markdown']), $this->requests[0]['body']);

        [$code] = $this->invoke(['beeperbz', '--mrkdwn', 'hi']);
        self::assertSame(0, $code);
        self::assertSame(http_build_query(['text' => 'hi', 'format' => 'rich', 'inline' => 'mrkdwn']), $this->requests[0]['body']);

        [$code] = $this->invoke(['beeperbz', '--rich', '--mrkdwn', 'hi']);
        self::assertSame(0, $code);
        self::assertStringContainsString('inline=mrkdwn', $this->requests[0]['body']);
    }

    public function testFlagsOverrideEnv(): void
    {
        [$code] = $this->invoke(['beeperbz', '--url=https://other.example.com', '--token', 'tYYYYYYYYY', 'hi']);

        self::assertSame(0, $code);
        self::assertSame('https://other.example.com/bz/tYYYYYYYYY', $this->requests[0]['url']);
    }

    public function testDoubleDashEndsOptions(): void
    {
        [$code] = $this->invoke(['beeperbz', '--', '--rich', 'x']);

        self::assertSame(0, $code);
        self::assertSame(http_build_query(['text' => '--rich x']), $this->requests[0]['body']);
    }

    public function testMissingConfigIsUsageError(): void
    {
        [$code, , $err] = $this->invoke(['beeperbz', 'hi'], []);

        self::assertSame(2, $code);
        self::assertStringContainsString('BEEPERBZ_TOKEN', $err);
        self::assertSame([], $this->requests);
    }

    public function testEmptyOrWhitespaceTextIsUsageError(): void
    {
        foreach ([['beeperbz', '   '], ['beeperbz']] as $argv) {
            [$code] = $this->invoke($argv, self::ENV, " \n");
            self::assertSame(2, $code);
            self::assertSame([], $this->requests);
        }
    }

    public function testUnknownFlagAndBadTimeoutAreUsageErrors(): void
    {
        foreach (['--nope', '--timeout=0', '--timeout=abc', '--timeout=-1', '-x'] as $arg) {
            [$code, , $err] = $this->invoke(['beeperbz', $arg, 'hi']);
            self::assertSame(2, $code, $arg);
            self::assertNotSame('', $err);
            self::assertSame([], $this->requests);
        }
    }

    public function testUnknownOptionNeverEchoesAGluedTokenOrValue(): void
    {
        [$code, , $err] = $this->invoke(['beeperbz', '-tXXXXXXXXX', 'x']);
        self::assertSame(2, $code);
        self::assertStringContainsString('unknown option "-t"', $err);
        self::assertStringNotContainsString('XXXXXXXXX', $err);

        [$code, , $err] = $this->invoke(['beeperbz', '--tokne=tXXXXXXXXX', 'x']);
        self::assertSame(2, $code);
        self::assertStringContainsString('--tokne', $err);
        self::assertStringNotContainsString('tXXXXXXXXX', $err);
        self::assertCount(0, $this->requests);
    }

    public function testValidTimeoutIsAccepted(): void
    {
        [$code] = $this->invoke(['beeperbz', '--timeout=2.5', 'hi']);

        self::assertSame(0, $code);
    }

    public function testInvalidArgumentFromTransportIsUsageError(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new \Symfony\Component\HttpClient\Exception\InvalidArgumentException('Invalid URL');
        });
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);

        $code = (new Application())->run(['beeperbz', 'hi'], self::ENV, $in, $out, $err, $http);

        rewind($err);
        self::assertSame(2, $code);
        self::assertStringNotContainsString('tXXXXXXXXX', (string)stream_get_contents($err));
    }

    public function testSendFailureExits1WithoutToken(): void
    {
        [$code, $out, $err] = $this->invoke(['beeperbz', 'hi'], self::ENV, '', 500);

        self::assertSame(1, $code);
        self::assertNotSame('', $err);
        foreach ([$out, $err] as $stream) {
            self::assertStringNotContainsString('tXXXXXXXXX', $stream);
            self::assertStringNotContainsString(rawurlencode('tXXXXXXXXX'), $stream);
        }
    }

    public function testHelpExits0AndHidesToken(): void
    {
        foreach (['--help', '-h'] as $flag) {
            [$code, $out] = $this->invoke(['beeperbz', $flag]);
            self::assertSame(0, $code);
            self::assertStringContainsString('Usage', $out);
            self::assertStringNotContainsString('tXXXXXXXXX', $out);
            self::assertSame([], $this->requests);
        }
    }

    public function testInvalidUtf8StdinPassesThrough(): void
    {
        [$code] = $this->invoke(['beeperbz'], self::ENV, "bad \xff");

        self::assertSame(0, $code);
        self::assertCount(1, $this->requests);
    }
}
