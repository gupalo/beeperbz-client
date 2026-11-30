<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

interface BeeperbzClientInterface
{
    /**
     * Sends plain text as a form-encoded `text` field.
     */
    public function send(string $token, string $text): void;

    /**
     * Sends rich markup as a form body with `format=rich` and the given inline syntax.
     */
    public function sendRich(string $token, string $markup, InlineSyntax $inline = InlineSyntax::Markdown): void;

    /**
     * Sends a structured message built with Message as a JSON body.
     */
    public function sendMessage(string $token, Message $message): void;
}
