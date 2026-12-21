<?php
declare(strict_types=1);

namespace CloudPrint;

final class Connector
{
    public function __construct(
        private Transport $http,
        private string $publicUrl,
        private string $apiUrl,
        private bool $demo,
    ) {
    }

    public function authorizeUrl(): string
    {
        return $this->baseUrl($this->publicUrl) . '/authorize';
    }

    public function start(string $region, string $return): array
    {
        if (!in_array($region, ['by', 'me'], true)) {
            throw new Failure('selectRegion');
        }

        $secret = bin2hex(random_bytes(32));
        $response = $this->post('/flows', $secret, ['region' => $region, 'return' => $return]);
        $id = $response['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{48}$/D', $id)) {
            throw new Failure('unavailable');
        }

        return ['id' => $id, 'secret' => $secret, 'expires' => time() + 600];
    }

    public function claim(array $flow): array
    {
        $claim = $this->post('/flows/' . $flow['id'] . '/claim', $flow['secret']);
        if (($claim['status'] ?? '') !== 'connected') {
            return $claim;
        }

        if (!in_array($claim['region'] ?? null, ['by', 'me'], true)
            || ($claim['demo'] ?? null) !== $this->demo
            || !is_string($claim['account'] ?? null) || $claim['account'] === ''
            || !is_string($claim['name'] ?? null)
        ) {
            throw new Failure('unavailable');
        }

        return [
            'id' => $flow['id'],
            'secret' => $flow['secret'],
            'status' => 'connected',
            'region' => $claim['region'],
            'demo' => $claim['demo'],
            'account' => $claim['account'],
            'name' => $claim['name'],
        ];
    }

    public function disconnect(array $link): void
    {
        $result = $this->post('/flows/' . $link['id'] . '/disconnect', $link['secret']);
        if (($result['ok'] ?? null) !== true) {
            throw new Failure('unavailable');
        }
    }

    public function client(array $link): Service
    {
        if (empty($link['id']) || empty($link['secret']) || empty($link['account'])
            || ($link['demo'] ?? null) !== $this->demo
            || !in_array($link['region'] ?? null, ['by', 'me'], true)
        ) {
            throw new Failure('connectPrinter');
        }

        $issued = $this->post('/flows/' . $link['id'] . '/token', $link['secret']);
        if (!is_string($issued['token'] ?? null) || $issued['token'] === '') {
            throw new Failure('unavailable');
        }

        $origin = $this->demo ? 'http://demo-cloudprint:8196' : 'https://public-api.cloudprint.' . $link['region'];
        return new Service($this->http, $origin, $issued['token']);
    }

    private function post(string $path, string $secret, array $data = []): array
    {
        $url = $this->baseUrl($this->apiUrl ?: $this->publicUrl);
        return $this->http->request($url . $path, $secret, $data);
    }

    private function baseUrl(string $url): string
    {
        $parts = parse_url($url);
        $schemes = $this->demo ? ['https', 'http'] : ['https'];
        if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', $schemes, true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            || !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            throw new Failure('connectorUrl');
        }

        return rtrim($url, '/');
    }
}
