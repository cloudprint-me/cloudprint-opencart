<?php
declare(strict_types=1);

namespace CloudPrint;

final class Connector
{
    private readonly string $api;
    private readonly string $publicUrl;
    private readonly string $endpoint;
    private readonly string $route;
    private readonly string $connectorId;

    public function __construct(
        private readonly Transport $http,
        string $publicUrl,
        string $connectorUrl,
        private readonly bool $demo,
        string $apiUrl = '',
        string $accountUrl = '',
    ) {
        $this->api = $this->origin($apiUrl, 'https://public-api.cloudprint.me');
        $account = $this->origin($accountUrl, 'https://my.cloudprint.me');
        if ($publicUrl === '' && $connectorUrl === '') {
            $this->publicUrl = $account . '/account-api/v1/stores';
            $this->endpoint = $this->api . '/developer-api/v1/stores';
        } else {
            $this->publicUrl = $this->baseUrl($publicUrl);
            $this->endpoint = $connectorUrl === '' ? $this->publicUrl : $this->baseUrl($connectorUrl);
        }

        $this->route = hash('sha256', $this->api . "\n" . $account);
        $this->connectorId = hash('sha256', $this->publicUrl . "\n" . $this->endpoint);
    }

    public static function fromEnvironment(Transport $http): self
    {
        $demo = getenv('CPOC_MODE') === 'demo';
        $demoApi = getenv('CPOC_DEMO_API_URL');
        $demoAccount = getenv('CPOC_DEMO_ACCOUNT_URL');
        if (!$demo && ($demoApi !== false || $demoAccount !== false)) {
            throw new Failure('connectorUrl');
        }

        return new self(
            $http,
            (string) getenv('CPOC_PUBLIC_URL'),
            (string) getenv('CPOC_CONNECTOR_API'),
            $demo,
            (string) ($demo ? $demoApi : getenv('CPOC_API_URL')),
            (string) ($demo ? $demoAccount : getenv('CPOC_ACCOUNT_URL')),
        );
    }

    public function direct(): bool
    {
        return str_ends_with($this->publicUrl, '/account-api/v1/stores');
    }

    public function authorizeUrl(): string
    {
        return $this->publicUrl . '/authorize';
    }

    public function start(string $return, int $store = 0): array
    {
        $secret = bin2hex(random_bytes(32));
        $request = ['route' => $this->route];
        if ($this->direct()) {
            $origin = preg_replace('~^(https?://[^/]+).*~', '$1', $return);
            $request += ['origin' => $origin, 'platform' => 'opencart', 'store' => (string) $store];
        } else {
            $request['return'] = $return;
        }
        $response = $this->post('/flows', $secret, $request);
        $id = $response['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{48}$/D', $id)) {
            throw new Failure('unavailable');
        }

        return [
            'id' => $id,
            'secret' => $secret,
            'route' => $this->route,
            'connector' => $this->connectorId,
            'expires' => time() + 600,
        ];
    }

    public function claim(array $flow): array
    {
        $this->checkRoute($flow);
        $claim = $this->post('/flows/' . $flow['id'] . '/claim', $flow['secret']);
        if (($claim['status'] ?? '') !== 'connected') {
            return $claim;
        }

        if (($claim['route'] ?? null) !== $flow['route']
            || ($claim['demo'] ?? null) !== $this->demo
            || !is_string($claim['account'] ?? null) || $claim['account'] === ''
            || !is_string($claim['name'] ?? null)
        ) {
            throw new Failure('unavailable');
        }

        return [
            'id' => $flow['id'],
            'secret' => $flow['secret'],
            'route' => $flow['route'],
            'connector' => $flow['connector'],
            'status' => 'connected',
            'demo' => $this->demo,
            'account' => $claim['account'],
            'name' => $claim['name'],
        ];
    }

    public function disconnect(array $link): void
    {
        // Never send the old connection secret to a replacement service.
        if (($link['demo'] ?? null) !== $this->demo || ($link['connector'] ?? null) !== $this->connectorId) {
            return;
        }
        $result = $this->post('/flows/' . $link['id'] . '/disconnect', $link['secret']);
        if (($result['ok'] ?? null) !== true) {
            throw new Failure('unavailable');
        }
    }

    public function client(array $link): Service
    {
        if (empty($link['id']) || empty($link['secret']) || empty($link['account'])
            || ($link['demo'] ?? null) !== $this->demo
        ) {
            throw new Failure('connectPrinter');
        }

        $this->checkRoute($link);
        $issued = $this->post('/flows/' . $link['id'] . '/token', $link['secret']);
        if (($issued['route'] ?? null) !== $link['route']
            || !is_string($issued['token'] ?? null) || $issued['token'] === ''
        ) {
            throw new Failure('unavailable');
        }

        return new Service($this->http, $this->api, $issued['token']);
    }

    private function checkRoute(array $link): void
    {
        if (($link['connector'] ?? null) !== $this->connectorId || ($link['route'] ?? null) !== $this->route) {
            throw new Failure('connectPrinter', '', 403);
        }
    }

    private function post(string $path, string $secret, array $data = []): array
    {
        return $this->http->request($this->endpoint . $path, $secret, $data);
    }

    private function origin(string $url, string $default): string
    {
        if ($url === '' && !$this->demo) {
            return $default;
        }
        if (!preg_match('~^(https?)://([a-z0-9.-]+|\[[a-f0-9:.]+\])(?::([1-9][0-9]{0,4}))?/?$~iD', $url, $parts)
            || (!$this->demo && strtolower($parts[1]) !== 'https')
            || !filter_var($url, FILTER_VALIDATE_URL) || (int) ($parts[3] ?? 0) > 65535
        ) {
            throw new Failure('connectorUrl');
        }
        $scheme = strtolower($parts[1]);
        $defaultPort = $scheme === 'https' ? '443' : '80';
        $port = $parts[3] ?? $defaultPort;
        return $scheme . '://' . strtolower($parts[2]) . ($port === $defaultPort ? '' : ':' . $port);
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
