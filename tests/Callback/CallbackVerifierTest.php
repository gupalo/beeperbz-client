<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Callback;

use Gupalo\BeeperbzClient\Callback\CallbackVerifier;
use Gupalo\BeeperbzClient\Callback\InvalidCallbackException;
use PHPUnit\Framework\TestCase;

final class CallbackVerifierTest extends TestCase
{
    private const SECRET = 'sXXXXXXXXX';
    private const TS = '1764590000';
    private const NOW = 1764590000;

    private static function sign(string $body, string $ts = self::TS, string $secret = self::SECRET): string
    {
        return 'v1=' . hash_hmac('sha256', "v1:$ts:$body", $secret);
    }

    private function verifier(int $tolerance = 300): CallbackVerifier
    {
        return new CallbackVerifier(self::SECRET, $tolerance);
    }

    public function testValid(): void
    {
        $b = ActionCallbackTest::BODY;
        self::assertTrue($this->verifier()->verify($b, self::TS, self::sign($b), self::NOW));
    }

    public function testAlteredBody(): void
    {
        $b = ActionCallbackTest::BODY;
        self::assertFalse($this->verifier()->verify($b . ' ', self::TS, self::sign($b), self::NOW));
        self::assertFalse($this->verifier()->verify(substr_replace($b, 'X', 5, 1), self::TS, self::sign($b), self::NOW));
    }

    public function testToleranceWindow(): void
    {
        $b = ActionCallbackTest::BODY;
        $sig = self::sign($b);
        $v = $this->verifier();
        self::assertTrue($v->verify($b, self::TS, $sig, self::NOW + 300));
        self::assertTrue($v->verify($b, self::TS, $sig, self::NOW - 300));
        self::assertFalse($v->verify($b, self::TS, $sig, self::NOW + 301));
        self::assertFalse($v->verify($b, self::TS, $sig, self::NOW - 301));
    }

    public function testDefaultNowIsCurrentTime(): void
    {
        $b = ActionCallbackTest::BODY;
        $ts = (string) time();
        self::assertTrue($this->verifier()->verify($b, $ts, self::sign($b, $ts)));
        self::assertFalse($this->verifier()->verify($b, self::TS, self::sign($b)));
    }

    public function testBadTimestamps(): void
    {
        $b = ActionCallbackTest::BODY;
        foreach (['12abc', '', '-5', ' 1764590000', "1764590000\n", null] as $ts) {
            $sig = self::sign($b, $ts ?? '');
            self::assertFalse($this->verifier()->verify($b, $ts, $sig, self::NOW), var_export($ts, true));
        }
    }

    public function testBadSignatures(): void
    {
        $b = ActionCallbackTest::BODY;
        $good = self::sign($b);
        $hex = substr($good, 3);
        $v = $this->verifier();
        self::assertFalse($v->verify($b, self::TS, null, self::NOW));
        self::assertFalse($v->verify($b, self::TS, $hex, self::NOW));
        self::assertFalse($v->verify($b, self::TS, 'v1=' . strtoupper($hex), self::NOW));
        self::assertFalse($v->verify($b, self::TS, 'v2=' . $hex, self::NOW));
        self::assertFalse($v->verify($b, self::TS, '', self::NOW));
    }

    public function testOtherSecret(): void
    {
        $b = ActionCallbackTest::BODY;
        self::assertFalse($this->verifier()->verify($b, self::TS, self::sign($b, self::TS, 'sYYYYYYYYY'), self::NOW));
    }

    public function testParseValid(): void
    {
        $b = ActionCallbackTest::BODY;
        $c = $this->verifier()->parse($b, self::TS, self::sign($b), self::NOW);

        self::assertSame('deploy.42', $c->action);
        self::assertSame('Approve', $c->label);
        self::assertSame(123, $c->messageId);
        self::assertSame("# Deploy 42\n...", $c->messageText);
        self::assertSame('slack', $c->platform);
        self::assertSame('U0123', $c->userId);
        self::assertSame('Ann', $c->userName);
        self::assertSame('alerts', $c->tokenName);
        self::assertSame('2026-12-01T12:00:00+00:00', $c->clickedAt->format(DATE_ATOM));
    }

    public function testParseBadSignature(): void
    {
        $b = ActionCallbackTest::BODY;
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessage('invalid signature');
        $this->verifier()->parse($b, self::TS, 'v1=' . str_repeat('0', 64), self::NOW);
    }

    public function testParseNullHeaders(): void
    {
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessage('invalid signature');
        $this->verifier()->parse(ActionCallbackTest::BODY, null, null, self::NOW);
    }

    public function testParseStale(): void
    {
        $b = ActionCallbackTest::BODY;
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessage('timestamp outside the allowed window');
        $this->verifier()->parse($b, self::TS, self::sign($b), self::NOW + 301);
    }

    public function testParseStaleWithBadSignatureReportsSignature(): void
    {
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessage('invalid signature');
        $this->verifier()->parse(ActionCallbackTest::BODY, self::TS, 'v1=bad', self::NOW + 301);
    }

    public function testParseMalformedBodyAfterValidSignature(): void
    {
        $b = '{"type":"other"}';
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessage('malformed body: type');
        $this->verifier()->parse($b, self::TS, self::sign($b), self::NOW);
    }

    public function testSecretNeverExposed(): void
    {
        $v = $this->verifier();

        ob_start();
        var_dump($v);
        print_r($v);
        var_dump((array) $v);
        $outputs = [
            'dump' => (string) ob_get_clean(),
            'print_r array' => print_r((array) $v, true),
            'var_export' => var_export($v, true),
        ];
        foreach ($outputs as $name => $out) {
            self::assertStringNotContainsString(self::SECRET, $out, $name);
        }

        $b = ActionCallbackTest::BODY;
        foreach ([
            fn () => $v->parse($b, self::TS, 'v1=bad', self::NOW),
            fn () => $v->parse($b, self::TS, self::sign($b), self::NOW + 999),
            fn () => $v->parse('{', self::TS, self::sign('{'), self::NOW),
        ] as $call) {
            try {
                $call();
                self::fail('expected exception');
            } catch (InvalidCallbackException $e) {
                self::assertStringNotContainsString(self::SECRET, $e->getMessage());
                self::assertStringNotContainsString('v1=', $e->getMessage());
            }
        }
    }

    public function testSerializeThrows(): void
    {
        $this->expectException(\LogicException::class);
        serialize($this->verifier());
    }

    public function testUnserializeThrows(): void
    {
        $this->expectException(\LogicException::class);
        $class = CallbackVerifier::class;
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class));
    }

    public function testEmptySecretRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CallbackVerifier('');
    }

    public function testNegativeToleranceRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CallbackVerifier(self::SECRET, -1);
    }
}
