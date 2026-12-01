<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Callback;

use Gupalo\BeeperbzClient\Callback\ActionCallback;
use Gupalo\BeeperbzClient\Callback\InvalidCallbackException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActionCallbackTest extends TestCase
{
    public const BODY = '{"type":"action","action":"deploy.42","label":"Approve","message":{"id":123,"text":"# Deploy 42\n..."},"user":{"platform":"slack","id":"U0123","name":"Ann"},"token":"alerts","clicked_at":"2026-12-01T12:00:00+00:00"}';

    /** @return array<string, mixed> */
    private static function data(): array
    {
        /** @var array<string, mixed> */
        return json_decode(self::BODY, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testFromJson(): void
    {
        $c = ActionCallback::fromJson(self::BODY);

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

    public function testExtraFieldsIgnored(): void
    {
        $d = self::data();
        $d['extra'] = 1;

        self::assertSame('deploy.42', ActionCallback::fromJson(json_encode($d, JSON_THROW_ON_ERROR))->action);
    }

    public function testFractionalClickedAtAccepted(): void
    {
        $d = self::data();
        $d['clicked_at'] = '2026-12-01T12:00:00.123+00:00';

        $c = ActionCallback::fromJson(json_encode($d, JSON_THROW_ON_ERROR));
        self::assertSame('2026-12-01T12:00:00+00:00', $c->clickedAt->format(DATE_ATOM));
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformed(): iterable
    {
        yield 'empty array' => ['[]', 'json'];
        yield 'string' => ['"x"', 'json'];
        yield 'null' => ['null', 'json'];
        yield 'broken' => ['{', 'json'];

        $mutate = static function (callable $f): string {
            $d = self::data();
            $f($d);

            return json_encode($d, JSON_THROW_ON_ERROR);
        };
        yield 'type' => [$mutate(static function (array &$d): void { $d['type'] = 'other'; }), 'type'];
        yield 'message.id string' => [$mutate(static function (array &$d): void { $d['message']['id'] = '123'; }), 'message.id'];
        yield 'user.name missing' => [$mutate(static function (array &$d): void { unset($d['user']['name']); }), 'user.name'];
        yield 'clicked_at' => [$mutate(static function (array &$d): void { $d['clicked_at'] = 'yesterday-ish'; }), 'clicked_at'];
        yield 'action int' => [$mutate(static function (array &$d): void { $d['action'] = 5; }), 'action'];
        yield 'message not object' => [$mutate(static function (array &$d): void { $d['message'] = 'x'; }), 'message.id'];
    }

    #[DataProvider('malformed')]
    public function testMalformed(string $json, string $field): void
    {
        try {
            ActionCallback::fromJson($json);
            self::fail('expected exception');
        } catch (InvalidCallbackException $e) {
            self::assertSame('malformed body: ' . $field, $e->getMessage());
        }
    }

    public function testReply(): void
    {
        self::assertSame('{"text":"Deployed ✅ by **Ann**"}', ActionCallback::reply('Deployed ✅ by **Ann**'));
    }
}
