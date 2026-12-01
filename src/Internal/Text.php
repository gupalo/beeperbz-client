<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Internal;

/**
 * Text helpers shared by Message::fromThrowable() and the Monolog handler.
 *
 * @internal
 */
final class Text
{
    private const HEADER_MAX = 150;

    /** Replaces invalid UTF-8, which would make preg_replace() fail and the JSON payload unencodable. */
    public static function clean(string $s): string
    {
        return mb_scrub($s, 'UTF-8');
    }

    /** Caps one entry so a few huge ones cannot push the message past server limits. */
    public static function cap(string $s, int $max = 500): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    /** One-line header: scrubbed, whitespace runs collapsed, trimmed, at most 150 chars. */
    public static function header(string $s): string
    {
        $s = self::clean($s);

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? $s), 0, self::HEADER_MAX);
    }

    /** The server has no escape syntax; a fenced block is kept verbatim, so only the fence needs guarding. */
    public static function fence(string $body): string
    {
        return "```\n" . str_replace('```', "'''", $body) . "\n```";
    }
}
