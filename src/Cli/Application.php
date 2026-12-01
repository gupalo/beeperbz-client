<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Cli;

use Gupalo\BeeperbzClient\BeeperbzClient;
use Gupalo\BeeperbzClient\Exception\BeeperbzException;
use Gupalo\BeeperbzClient\InlineSyntax;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The `beeperbz` command line: sends one message and exits 0 (sent), 1 (send failed) or 2 (usage).
 * Never writes the token to its output; exception messages come already redacted.
 */
final class Application
{
    private const string USAGE = <<<'TXT'
        Usage: beeperbz [--rich] [--mrkdwn] [--url=URL] [--token=TOKEN] [--timeout=SEC] [--] [TEXT...]
               beeperbz --help

        Sends TEXT (arguments joined by a space) to a beeperbz server. With no arguments,
        or a single "-", the text is read from standard input.

        Options:
          --rich           send as rich markup (format=rich)
          --mrkdwn         rich markup with mrkdwn inline syntax (implies --rich)
          --url=URL        server base URL (default: $BEEPERBZ_URL)
          --token=TOKEN    token (default: $BEEPERBZ_TOKEN)
          --timeout=SEC    request timeout in seconds, a positive number (default: 15)
          -h, --help       show this help

        Exit status: 0 sent, 1 send failed, 2 usage error.

        TXT;

    /**
     * @param list<string>          $argv program name first
     * @param array<string, string> $env
     * @param resource              $stdin
     * @param resource              $stdout
     * @param resource              $stderr
     */
    public function run(array $argv, array $env, $stdin, $stdout, $stderr, ?HttpClientInterface $http = null): int
    {
        $url = $env['BEEPERBZ_URL'] ?? '';
        $token = $env['BEEPERBZ_TOKEN'] ?? '';
        $timeout = null;
        $rich = false;
        $mrkdwn = false;
        $words = [];

        $args = array_slice($argv, 1);
        $count = count($args);
        for ($i = 0; $i < $count; ++$i) {
            $arg = $args[$i];

            if ($arg === '--') {
                array_push($words, ...array_slice($args, $i + 1));
                break;
            }
            if ($arg === '--help' || $arg === '-h') {
                fwrite($stdout, self::USAGE);

                return 0;
            }
            if ($arg === '--rich') {
                $rich = true;
                continue;
            }
            if ($arg === '--mrkdwn') {
                $mrkdwn = true;
                continue;
            }
            if ($arg === '-' || preg_match('/^(--|-[A-Za-z])/', $arg) !== 1) {
                $words[] = $arg;
                continue;
            }

            // Never echo more than the option name: a value (or a token glued to a short option) stays out of the output.
            $name = str_starts_with($arg, '--') ? $arg : substr($arg, 0, 2);
            $value = null;
            if (str_starts_with($arg, '--') && ($eq = strpos($arg, '=')) !== false) {
                $name = substr($arg, 0, $eq);
                $value = substr($arg, $eq + 1);
            }
            if (!in_array($name, ['--url', '--token', '--timeout'], true)) {
                return $this->usageError($stderr, sprintf('unknown option "%s"', $name));
            }
            if ($value === null) {
                if ($i + 1 >= $count) {
                    return $this->usageError($stderr, sprintf('option %s needs a value', $name));
                }
                $value = $args[++$i];
            }

            switch ($name) {
                case '--url':
                    $url = $value;
                    break;
                case '--token':
                    $token = $value;
                    break;
                default:
                    if (!is_numeric($value) || (float)$value <= 0 || !is_finite((float)$value)) {
                        return $this->usageError($stderr, '--timeout must be a positive number of seconds');
                    }
                    $timeout = (float)$value;
            }
        }

        if ($url === '') {
            return $this->usageError($stderr, 'no server URL: set BEEPERBZ_URL or pass --url');
        }
        if ($token === '') {
            return $this->usageError($stderr, 'no token: set BEEPERBZ_TOKEN or pass --token');
        }

        if ($words === [] && stream_isatty($stdin)) {
            return $this->usageError($stderr, 'no message: pass TEXT or pipe it on standard input');
        }
        if ($words === [] || $words === ['-']) {
            $text = (string)stream_get_contents($stdin);
            if (str_ends_with($text, "\n")) {
                $text = substr($text, 0, -1);
            }
        } else {
            $text = implode(' ', $words);
        }
        if (trim($text) === '') {
            return $this->usageError($stderr, 'empty message');
        }

        if ($http === null && $timeout !== null) {
            $http = HttpClient::create(['timeout' => $timeout, 'max_redirects' => 0]);
        }

        try {
            $client = BeeperbzClient::create($url, null, $http);
            if ($rich || $mrkdwn) {
                $client->sendRich($token, $text, $mrkdwn ? InlineSyntax::Mrkdwn : InlineSyntax::Markdown);
            } else {
                $client->send($token, $text);
            }
        } catch (BeeperbzException $e) {
            fwrite($stderr, sprintf("beeperbz: %s\n", $e->getMessage()));

            return 1;
        } catch (\InvalidArgumentException $e) {
            fwrite($stderr, sprintf("beeperbz: %s\n", $e->getMessage()));

            return 2;
        }

        return 0;
    }

    /** @param resource $stderr */
    private function usageError($stderr, string $message): int
    {
        fwrite($stderr, sprintf("beeperbz: %s\n\n%s", $message, self::USAGE));

        return 2;
    }
}
