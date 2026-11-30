<?php

declare(strict_types=1);

/*
 * Runs one failing send in a fresh process with stack-trace arguments enabled and prints every view of
 * the exception (message, trace string, print_r, var_dump). A fresh process keeps the trace short, so
 * PHPUnit's own objects do not end up in the dump. Usage: php trace-probe.php <500|network|request> <sync|async|wait> <token>
 */

use Gupalo\BeeperbzClient\BeeperbzClient;
use Gupalo\BeeperbzClient\HttpTransport;
use Symfony\Component\HttpClient\Exception\TransportException as SymfonyTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

ini_set('zend.exception_ignore_args', '0');

$args = $_SERVER['argv'] ?? [];
if (!is_array($args) || count($args) !== 4) {
    fwrite(STDERR, "usage: trace-probe.php <500|network|request> <sync|async|wait> <token>\n");
    exit(2);
}
[$scenario, $mode, $token] = array_map(strval(...), array_slice($args, 1));

$http = match ($scenario) {
    '500' => new MockHttpClient(new MockResponse('', ['http_code' => 500])),
    'network' => new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host'])),
    default => new MockHttpClient(static function (string $method, string $url): never {
        throw new SymfonyTransportException(sprintf('Host is blocked for "%s"', $url));
    }),
};
$transport = new HttpTransport($http, 'https://beeperbz.example.com');
$client = new BeeperbzClient($transport);

try {
    match ($mode) {
        'sync' => $client->send($token, 'hello'),
        'async' => $client->sendAsync($token, 'hello')->wait(),
        default => $transport->start($token, ['body' => ['text' => 'hello']])->wait(),
    };
    echo "NO EXCEPTION\n";
} catch (Throwable $e) {
    echo 'CLASS ', $e::class, "\n";
    echo 'ARGS ', count($e->getTrace()[0]['args'] ?? []), "\n";
    echo $e->getMessage(), "\n", $e->getTraceAsString(), "\n", $e, "\n", print_r($e, true), "\n";
    var_dump($e);
}
