<?php
declare(strict_types=1);

namespace CloudPrint;

final class Connector
{
    public function __construct(
        private Transport $http,
        private string $publicUrl,
        private string $connectorUrl,
        private bool $demo,
        private string $apiUrl = '',
        private string $accountUrl = '',
    ) {
        if ($this->publicUrl === '' && $this->connectorUrl === '') {
            $account = $this->demo ? 'http://localhost:28481' : $this->origin($accountUrl, 'https://my.cloudprint.me');
            $this->publicUrl = $account . '/account-api/v1/stores';
            $this->connectorUrl = $this->apiOrigin() . '/developer-api/v1/stores';
        }
    }

    public function direct(): bool
    {
        return str_ends_with($this->publicUrl, '/account-api/v1/stores');
    }

    public function authorizeUrl(): string
    {
        return $this->baseUrl($this->publicUrl) . '/authorize';
    }

    public function start(string $return, int $store = 0): array
    {
        $route = $this->route();
        $connector = $this->connectorId();
        $secret = bin2hex(random_bytes(32));
        $request = ['route' => $route];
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
            'route' => $route,
            'connector' => $connector,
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
        if (($link['demo'] ?? null) !== $this->demo || ($link['connector'] ?? null) !== $this->connectorId()) {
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

        return new Service($this->http, $this->apiOrigin(), $issued['token']);
    }

    private function checkRoute(array $link): void
    {
        if (($link['connector'] ?? null) !== $this->connectorId() || ($link['route'] ?? null) !== $this->route()) {
            throw new Failure('connectPrinter', '', 403);
        }
    }

    private function connectorId(): string
    {
        return hash('sha256', $this->baseUrl($this->publicUrl) . "\n" . $this->endpoint());
    }

    private function route(): string
    {
        $account = $this->demo
            ? ($this->directDemo() ? 'http://localhost:28481' : 'http://127.0.0.1:8196')
            : $this->origin($this->accountUrl, 'https://my.cloudprint.me');
        return hash('sha256', $this->apiOrigin() . "\n" . $account);
    }

    private function directDemo(): bool
    {
        return $this->demo && $this->publicUrl === 'http://localhost:28481/account-api/v1/stores';
    }

    private function apiOrigin(): string
    {
        return $this->demo
            ? ($this->directDemo() ? 'http://demo-cloudprint:8080' : 'http://demo-cloudprint:8196')
            : $this->origin($this->apiUrl, 'https://public-api.cloudprint.me');
    }

    private function origin(string $url, string $default): string
    {
        if ($url === '') {
            return $default;
        }
        if (!preg_match('~^https://([a-z0-9.-]+|\[[a-f0-9:.]+\])(?::([1-9][0-9]{0,4}))?/?$~iD', $url, $parts)
            || !filter_var($url, FILTER_VALIDATE_URL) || (int) ($parts[2] ?? 443) > 65535
        ) {
            throw new Failure('connectorUrl');
        }
        $port = $parts[2] ?? '443';
        return 'https://' . strtolower($parts[1]) . ($port === '443' ? '' : ':' . $port);
    }

    private function endpoint(): string
    {
        return $this->baseUrl($this->connectorUrl === '' ? $this->publicUrl : $this->connectorUrl);
    }

    private function post(string $path, string $secret, array $data = []): array
    {
        return $this->http->request($this->endpoint() . $path, $secret, $data);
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
