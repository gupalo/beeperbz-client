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
    /** Below Slack's 3 000 per section, leaving room for the server's own conversion. */
    private const SECTION_MAX = 2900;
    /** "```\n" + "\n```". */
    private const FENCE_OVERHEAD = 8;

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

    /** Fenced code is kept verbatim by the server (no markup, no escapes), so only the fence needs guarding. */
    public static function fence(string $body): string
    {
        return "```\n" . str_replace('```', "'''", $body) . "\n```";
    }

    /**
     * Length of $s as Slack counts it: the server sends `&`, `<` and `>` as HTML entities, also inside
     * fenced code, and Slack's 3 000-char section limit applies to that.
     */
    public static function slackLength(string $s): int
    {
        return mb_strlen($s) + 4 * substr_count($s, '&') + 3 * substr_count($s, '<') + 3 * substr_count($s, '>');
    }

    /**
     * Packs lines into fenced sections that each stay within $max Slack characters. The server splits a
     * longer section at a line break without knowing about fences, which leaves one half unclosed and the
     * other half's closing fence stray. Lines are kept whole (callers cap them); order is preserved.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public static function fencedSections(array $lines, int $max = self::SECTION_MAX): array
    {
        $sections = [];
        $chunk = [];
        $length = self::FENCE_OVERHEAD;
        foreach ($lines as $line) {
            $lineLength = self::slackLength($line) + 1;
            if ($chunk !== [] && $length + $lineLength > $max) {
                $sections[] = self::fence(implode("\n", $chunk));
                $chunk = [];
                $length = self::FENCE_OVERHEAD;
            }
            $chunk[] = $line;
            $length += $lineLength;
        }
        if ($chunk !== []) {
            $sections[] = self::fence(implode("\n", $chunk));
        }

        return $sections;
    }
}
