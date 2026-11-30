<?php

declare(strict_types=1);

/**
 * Smoke test against a real server. Usage: php examples/send.php
 * Needs .env.local (see .env.local.example) with BEEPERBZ_BASE_URL and BEEPERBZ_TOKEN.
 */

require __DIR__ . '/../vendor/autoload.php';

use Gupalo\BeeperbzClient\Block\Button;
use Gupalo\BeeperbzClient\BeeperbzClient;
use Gupalo\BeeperbzClient\ButtonStyle;
use Gupalo\BeeperbzClient\HttpTransport;
use Gupalo\BeeperbzClient\Message;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\HttpClient\HttpClient;

$env = @parse_ini_file(__DIR__ . '/../.env.local');
if ($env === false) {
    fwrite(STDERR, "Error: cannot read .env.local (copy .env.local.example)\n");
    exit(1);
}
$baseUrl = $env['BEEPERBZ_BASE_URL'] ?? '';
$token = $env['BEEPERBZ_TOKEN'] ?? '';
if ($baseUrl === '' || $token === '') {
    fwrite(STDERR, "Error: fill BEEPERBZ_BASE_URL and BEEPERBZ_TOKEN in .env.local\n");
    exit(1);
}

$logger = new Logger('beeperbz');
$logger->pushHandler(new StreamHandler('php://stderr', Level::Debug));

// An unknown token only answers after 3-5 s, so keep the timeout generous.
$client = new BeeperbzClient(new HttpTransport(HttpClient::create(['timeout' => 15]), $baseUrl, $logger));

$client->send($token, 'beeperbz-client smoke test: plain');

$client->sendRich($token, <<<'RICH'
# beeperbz-client smoke test
Mode:: rich
---
Some **bold** text and `code`
[Docs](https://example.com/docs){button primary}
RICH);

$client->sendMessage($token, Message::create()
    ->header('beeperbz-client smoke test')
    ->fields(['Mode' => 'json', 'Status' => 'ok'])
    ->divider()
    ->section('Sent via the **Message** builder')
    ->context('smoke test')
    ->buttons(
        Button::link('Open', 'https://example.com', ButtonStyle::Primary),
        Button::link('Logs', 'https://example.com/logs'),
    )
    ->fallbackText('beeperbz-client smoke test: json'));

echo "Accepted by the server (this does not prove delivery).\n";
