<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Testing;

use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;

/**
 * One call recorded by InMemoryBeeperbzClient. `text` is set for send/sendRich, `inline` for
 * sendRich, `message` for sendMessage.
 */
final readonly class SentMessage
{
    public const string SEND = 'send';
    public const string SEND_RICH = 'sendRich';
    public const string SEND_MESSAGE = 'sendMessage';

    public function __construct(
        public string $method,
        public string $token,
        public ?string $text,
        public ?InlineSyntax $inline,
        public ?Message $message,
    ) {
    }
}
