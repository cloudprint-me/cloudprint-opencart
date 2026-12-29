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

$base = 'https://bridge.example.test';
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

foreach (['ftp://api.example.test', 'http://user@api.example.test', 'http://api.example.test:65536',
          'http://api.example.test/path', 'http://api.example.test?', 'http://api.example.test#fragment'] as $invalid) {
    blocked(fn() => (new Connector(new Transport(), '', '', true, $invalid, $base))->start($return));
    blocked(fn() => (new Connector(new Transport(), $base, '', true, $base, $invalid))->start($return));
}

foreach (['http://bridge.example.test', 'https://user@bridge.example.test', 'https://bridge.example.test?key'] as $invalid) {
    blocked(fn() => (new Connector(new Transport(), $invalid, '', false))->start($return));
    blocked(fn() => (new Connector(new Transport(), $base, $invalid, false))->start($return));
}

$demoApi = 'http://api.example.test';
$demoAccount = 'http://account.example.test';
$demoRoute = hash('sha256', $demoApi . "\n" . $demoAccount);
foreach ([['', ''], [$demoApi, ''], ['', $demoAccount]] as [$api, $account]) {
    foreach (['', $base] as $public) {
        blocked(fn() => (new Connector(new Transport(), $public, '', true, $api, $account))->start($return));
    }
}

putenv('CPOC_MODE=demo');
putenv('CPOC_API_URL=https://service.example.test');
putenv('CPOC_ACCOUNT_URL=https://profile.example.test');
putenv('CPOC_DEMO_API_URL');
putenv('CPOC_DEMO_ACCOUNT_URL');
putenv("CPOC_PUBLIC_URL=$base");
putenv('CPOC_CONNECTOR_API');
blocked(fn() => Connector::fromEnvironment(new Transport())->start($return));
putenv('CPOC_DEMO_API_URL=http://API.example.test:80/');
putenv("CPOC_DEMO_ACCOUNT_URL=$demoAccount");
$demo = Connector::fromEnvironment(new Transport());
$requests = [["$base/flows", ['id' => $id], 200, ['route' => $demoRoute, 'return' => $return]]];
check($demo->start($return)['route'] === $demoRoute && !$requests, 'Demo must ignore production overrides');

putenv('CPOC_PUBLIC_URL');
$direct = Connector::fromEnvironment(new Transport());
check($direct->authorizeUrl() === "$demoAccount/account-api/v1/stores/authorize", 'Direct sign-in destination');
$endpoint = "$demoApi/developer-api/v1/stores";
$requests = [
    ["$endpoint/flows", ['id' => $id], 200, [
        'route' => $demoRoute, 'origin' => 'https://shop.example.test', 'platform' => 'opencart', 'store' => '2',
    ]],
    ["$endpoint/flows/$id/claim", [
        'demo' => true, 'route' => $demoRoute, 'status' => 'connected', 'account' => '2', 'name' => 'Test store',
    ]],
    ["$endpoint/flows/$id/token", ['token' => 'issued', 'route' => $demoRoute]],
    ["$demoApi/api/v1/printers?limit=100", ['printers' => [], 'next_cursor' => null]],
];
$demoFlow = $direct->start($return, 2);
$demoLink = $direct->claim($demoFlow);
check($direct->client($demoLink)->printers() === [] && !$requests, 'Direct demo API destination');
blocked(fn() => $demo->client($demoLink));
putenv('CPOC_DEMO_ACCOUNT_URL');
blocked(fn() => Connector::fromEnvironment(new Transport())->claim($demoFlow));
blocked(fn() => Connector::fromEnvironment(new Transport())->client($demoLink));
blocked(fn() => Connector::fromEnvironment(new Transport())->disconnect($demoLink));
foreach (['CPOC_MODE', 'CPOC_MODE=demoo'] as $mode) {
    putenv($mode);
    foreach ([[$demoApi, null], [null, $demoAccount], [$demoApi, $demoAccount]] as [$api, $account]) {
        putenv($api === null ? 'CPOC_DEMO_API_URL' : "CPOC_DEMO_API_URL=$api");
        putenv($account === null ? 'CPOC_DEMO_ACCOUNT_URL' : "CPOC_DEMO_ACCOUNT_URL=$account");
        blocked(fn() => Connector::fromEnvironment(new Transport())->start($return));
    }
}
putenv('CPOC_MODE');
putenv('CPOC_DEMO_API_URL');
putenv('CPOC_DEMO_ACCOUNT_URL');
$live = Connector::fromEnvironment(new Transport());
check($live->authorizeUrl() === 'https://profile.example.test/account-api/v1/stores/authorize', 'Live account override');
blocked(fn() => $live->client($demoLink));
$requests = [['https://service.example.test/developer-api/v1/stores/flows', ['id' => $id], 200, [
    'route' => hash('sha256', "https://service.example.test\nhttps://profile.example.test"),
    'origin' => 'https://shop.example.test', 'platform' => 'opencart', 'store' => '2',
]]];
check($live->start($return, 2)['id'] === $id && !$requests, 'Live API override');

putenv('CPOC_API_URL');
putenv('CPOC_ACCOUNT_URL');
$builtin = Connector::fromEnvironment(new Transport());
check($builtin->authorizeUrl() === 'https://my.cloudprint.me/account-api/v1/stores/authorize', 'Account endpoint');
$requests = [['https://public-api.cloudprint.me/developer-api/v1/stores/flows', ['id' => $id], 200, [
    'route' => hash('sha256', "https://public-api.cloudprint.me\nhttps://my.cloudprint.me"),
    'origin' => 'https://shop.example.test', 'platform' => 'opencart', 'store' => '2',
]]];
check($builtin->start($return, 2)['id'] === $id && !$requests, 'Store isolation');

echo "CloudPrint endpoint checks passed.\n";
