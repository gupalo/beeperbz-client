<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Testing;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;

/**
 * Records every call instead of sending it, for assertions in application tests.
 */
final class InMemoryBeeperbzClient implements BeeperbzClientInterface
{
    /** @var list<SentMessage> */
    private array $sent = [];

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
        $this->sent[] = new SentMessage(SentMessage::SEND, $token, $text, null, null);
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
        $this->sent[] = new SentMessage(SentMessage::SEND_RICH, $token, $markup, $inline, null);
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        $this->sent[] = new SentMessage(SentMessage::SEND_MESSAGE, $token, null, null, $message);
    }

    /**
     * @return list<SentMessage> in call order
     */
    public function getSent(): array
    {
        return $this->sent;
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
