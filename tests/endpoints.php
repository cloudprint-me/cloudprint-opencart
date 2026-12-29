<?php
declare(strict_types=1);

namespace CloudPrint;

foreach (['failure', 'transport', 'service', 'connector', 'ordercontext'] as $name) {
    require __DIR__ . '/../upload/system/library/cloudprint/' . $name . '.php';
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

// Exercise the real transport without opening any network connections.
function curl_init(string $url): object
{
    return (object) ['url' => $url];
}

function curl_setopt_array(object $curl, array $options): void
{
    check($options[CURLOPT_FOLLOWLOCATION] === false, 'Redirects must stay disabled');
    $curl->options = $options;
}

function curl_exec(object $curl): string
{
    $expected = array_shift($GLOBALS['requests']);
    check($expected && $curl->url === $expected[0], 'Unexpected outbound request');
    if (isset($expected[3])) {
        $body = json_decode($curl->options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
        check($body === $expected[3], 'Unexpected connection parameters');
    }
    $curl->status = $expected[2] ?? 200;
    return json_encode($expected[1], JSON_THROW_ON_ERROR);
}

function curl_getinfo(object $curl, int $info): int
{
    return $curl->status;
}

function blocked(callable $call): void
{
    try {
        $call();
    } catch (Failure) {
        return;
    }
    throw new \RuntimeException('Expected an invalid or changed connection to be blocked');
}

$base = 'https://connector.example.test';
$return = 'https://shop.example.test/index.php?route=extension/module/cloudprint/finish';
$id = str_repeat('a', 48);
foreach ([
    ['', '', 'https://public-api.cloudprint.me', 'https://my.cloudprint.me'],
    [
        'https://API.example.test:8443/', 'https://account.example.test:443',
        'https://api.example.test:8443', 'https://account.example.test',
    ],
] as [$api, $account, $expectedApi, $expectedAccount]) {
    $connector = new Connector(new Transport(), $base, '', false, $api, $account);
    $route = hash('sha256', $expectedApi . "\n" . $expectedAccount);
    $connected = ['status' => 'connected', 'route' => $route, 'demo' => false, 'account' => '1', 'name' => 'Shop'];
    $requests = [
        ["$base/flows", ['id' => $id], 200, ['route' => $route, 'return' => $return]],
        ["$base/flows/$id/claim", $connected + ['api_url' => 'https://wrong.example.test']],
        ["$base/flows/$id/token", ['token' => 'issued', 'route' => $route, 'api_url' => 'https://wrong.example.test']],
        ["$expectedApi/api/v1/printers?limit=100", ['printers' => [], 'next_cursor' => null]],
    ];
    $flow = $connector->start($return);
    $link = $connector->claim($flow);
    check($connector->client($link)->printers() === [] && !$requests, 'Unexpected API destination');
    $requests = [["$base/flows/$id/claim", ['route' => 'unknown'] + $connected]];
    blocked(fn() => $connector->claim($flow));
    foreach ([[], ['route' => 'unknown']] as $invalid) {
        $requests = [["$base/flows/$id/token", ['token' => 'issued'] + $invalid]];
        blocked(fn() => $connector->client($link));
    }
    $requests = [["$base/flows/$id/token", ['token' => 'redirected', 'route' => $route], 307]];
    blocked(fn() => $connector->client($link));
    check(!$requests, 'Missing redirect test');
    $order = ['order_id' => 1, 'store_id' => 0];
    $context = new OrderContext($order, 1, ['link' => $link]);
    $job = ['account' => $context->account, 'store_id' => 0, 'user_id' => 1];
    $context->checkPending($job);
    if (isset($previous)) {
        blocked(fn() => $context->checkPending($previous));
    }
    $previous = $job;
    foreach ([
        new Connector(new Transport(), $base, '', false, 'https://different.example.test', $account),
        new Connector(new Transport(), $base, '', false, $api, 'https://different.example.test'),
        new Connector(new Transport(), $base, 'https://other.example.test', false, $api, $account),
    ] as $changed) {
        blocked(fn() => $changed->client($link));
        blocked(fn() => $changed->claim($flow));
    }
    $replacement = new Connector(new Transport(), 'https://other.example.test', '', false, $api, $account);
    $replacement->disconnect($link);
    $requests = [["$base/flows/$id/disconnect", ['ok' => true]]];
    $connector->disconnect($link);
    check(!$requests, 'Disconnect did not reach the original service');
    unset($link['route']);
    blocked(fn() => $connector->client($link));
}

foreach (['http://host.test', 'host.test', 'https://user@host.test', 'https://host.test/path',
          'https://host.test?', 'https://host.test#fragment', 'https://host.test:0', 'https://host.test:65536',
          'https://host.test//', "https://host.test\n", 'https://host.test:'] as $invalid) {
    blocked(fn() => (new Connector(new Transport(), $base, '', false, $invalid))->start($return));
    blocked(fn() => (new Connector(new Transport(), $base, '', false, '', $invalid))->start($return));
}

$demo = new Connector(new Transport(), $base, '', true, 'https://api.example.test', 'https://account.example.test');
$demoRoute = hash('sha256', "http://demo-cloudprint:8196\nhttp://127.0.0.1:8196");
$requests = [["$base/flows", ['id' => $id], 200, ['route' => $demoRoute, 'return' => $return]]];
check($demo->start($return)['route'] === $demoRoute && !$requests, 'Demo must ignore origin overrides');

$builtin = new Connector(new Transport(), '', '', false);
check($builtin->authorizeUrl() === 'https://my.cloudprint.me/account-api/v1/stores/authorize', 'Account endpoint');
$requests = [['https://public-api.cloudprint.me/developer-api/v1/stores/flows', ['id' => $id], 200, [
    'route' => hash('sha256', "https://public-api.cloudprint.me\nhttps://my.cloudprint.me"),
    'origin' => 'https://shop.example.test', 'platform' => 'opencart', 'store' => '2',
]]];
check($builtin->start($return, 2)['id'] === $id && !$requests, 'Store isolation');

echo "CloudPrint endpoint checks passed.\n";
