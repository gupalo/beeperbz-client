<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Tests\Monolog;

use Gupalo\BeeperbzClient\BeeperbzClientInterface;
use Gupalo\BeeperbzClient\InlineSyntax;
use Gupalo\BeeperbzClient\Message;

final class CallbackClient implements BeeperbzClientInterface
{
    private int $calls = 0;

    public function __construct(public ?\Closure $onSend = null)
    {
    }

    public function calls(): int
    {
        return $this->calls;
    }

    public function send(#[\SensitiveParameter] string $token, string $text): void
    {
    }

    public function sendRich(#[\SensitiveParameter] string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void
    {
    }

    public function sendMessage(#[\SensitiveParameter] string $token, Message $message): void
    {
        ++$this->calls;
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
    }
}
