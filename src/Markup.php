<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

/**
 * Helpers for building rich markup (`sendRich()` and `Message` texts with InlineSyntax::Markdown).
 */
final class Markup
{
    /**
     * Makes untrusted text literal: backslash-escapes every ASCII punctuation character
     * (``!"#$%&'()*+,-./:;<=>?@[\]^_`{|}~``), the exact set the server unescapes. The result shows
     * as written: no formatting, links, buttons, headers, fields or other blocks.
     *
     * Only for InlineSyntax::Markdown (the default). With InlineSyntax::Mrkdwn, and inside code
     * spans or fenced code, the server keeps backslashes as written. Not idempotent: escape once.
     */
    public static function escape(string $text): string
    {
        return (string) preg_replace('/[!-\/:-@\[-`{-~]/', '\\\\$0', $text);
    }
}
