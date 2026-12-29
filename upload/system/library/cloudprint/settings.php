<?php
declare(strict_types=1);

namespace CloudPrint;

final class Settings
{
    public function __construct(
        private Storage $storage,
        private Connector $connector,
        private Languages $languages,
        private Pdf $pdf,
        private \Session $session,
    ) {
    }

    public function load(int $store): array
    {
        $config = $this->storage->config($store);
        $flow = $this->session->data['cpoc_flow'][$store] ?? null;
        if (!$flow || $flow['expires'] < time()) {
            unset($this->session->data['cpoc_flow'][$store]);
            return $config;
        }

        if (($config['link']['id'] ?? '') !== $flow['previous']) {
            unset($this->session->data['cpoc_flow'][$store]);
            throw new Failure('stale');
        }

        try {
            $link = $this->connector->claim($flow);
        } catch (Failure $failure) {
            if (in_array($failure->getCode(), [403, 410], true)) {
                unset($this->session->data['cpoc_flow'][$store]);
            }
            throw $failure;
        }

        if (in_array($link['status'] ?? '', ['pending', 'consent', 'verifying'], true)) {
            return $config;
        }
        if (($link['status'] ?? '') !== 'connected') {
            unset($this->session->data['cpoc_flow'][$store]);
            if (($link['status'] ?? '') !== 'cancelled') {
                throw new Failure('unavailable');
            }
            $this->session->data['cpoc_store_notice'][$store] = $this->languages->labels['cancelled'];
            return $config;
        }

        $updated = ['link' => $link, 'language' => $config['language'] ?? ''];
        $this->storage->save($store, $config, $updated);
        unset($this->session->data['cpoc_flow'][$store]);
        if (isset($config['link'])) {
            $this->connector->disconnect($config['link']);
        }
        return $updated;
    }

    public function form(int $store, array $config, string $language): array
    {
        $version = $this->version($store, $config, $language);
        $test = $this->session->data['cpoc_test'][$store] ?? null;
        if (($test['version'] ?? '') !== $version) {
            $test = ['version' => $version, 'key' => $this->storage->newKey()];
            $this->session->data['cpoc_test'][$store] = $test;
        }

        $message = $this->session->data['cpoc_store_notice'][$store] ?? '';
        unset($this->session->data['cpoc_store_notice'][$store]);
        return [
            'version' => $version, 'test_key' => $test['key'], 'message' => $message,
            'direct' => $this->connector->direct(),
        ];
    }

    public function submit(int $store, array $config, string $language, array $post): ?array
    {
        if (($post['version'] ?? '') !== $this->version($store, $config, $language)) {
            throw new Failure('stale');
        }

        switch ($post['action'] ?? '') {
            case 'ui':
                $preference = $this->languages->supported($post['ui'] ?? '') ?? 'auto';
                $this->session->data['cpoc_ui'] = $preference;
                setcookie('cpoc_ui', $preference, [
                    'expires' => time() + 31536000,
                    'path' => '/',
                    'secure' => !empty($_SERVER['HTTPS']),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
                break;
            case 'connect':
                $authorize = $this->connector->authorizeUrl();
                $flow = $this->connector->start(
                    $this->connector->direct() ? HTTPS_SERVER : HTTPS_CATALOG . 'index.php?route=extension/module/cloudprint/finish',
                    $store,
                );
                $flow['previous'] = $config['link']['id'] ?? '';
                $this->session->data['cpoc_flow'][$store] = $flow;
                return ['flow' => $flow['id'], 'authorize' => $authorize, 'direct' => $this->connector->direct()];
            case 'disconnect':
                unset($this->session->data['cpoc_flow'][$store]);
                if (isset($config['link'])) {
                    $this->connector->disconnect($config['link']);
                }
                $this->storage->save($store, $config, ['language' => $config['language'] ?? '']);
                break;
            case 'language':
                $value = $post['language'] ?? '';
                if (!is_string($value) || ($value !== '' && !isset($this->languages->packs()[$value]))) {
                    throw new Failure('stale');
                }
                $this->storage->save($store, $config, array_replace($config, ['language' => $value]));
                break;
            case 'printer':
                $printer = $post['printer'] ?? '';
                if (!is_string($printer) || !isset($this->connector->client($config['link'] ?? [])->printers()[$printer])) {
                    throw new Failure('accountPrinter');
                }
                $this->storage->save($store, $config, array_replace($config, ['printer' => $printer]));
                break;
            case 'test':
                $this->testPage($store, $config, $language, $post['test_key'] ?? '');
                break;
            default:
                throw new Failure('stale');
        }

        return null;
    }

    private function version(int $store, array $config, string $language): string
    {
        return hash('sha256', json_encode([$store, $config, $language], JSON_THROW_ON_ERROR));
    }

    private function testPage(int $store, array $config, string $language, string $key): void
    {
        $test = $this->session->data['cpoc_test'][$store] ?? [];
        if (empty($config['printer']) || ($test['key'] ?? null) !== $key
            || ($test['version'] ?? '') !== $this->version($store, $config, $language)
        ) {
            throw new Failure('firstSave');
        }

        $label = $this->languages->testLabel($language);
        $receipt = $this->connector->client($config['link'])->dispatch(
            $key,
            $config['printer'],
            $this->pdf->sample($language, $label),
            'cloudprint-test.pdf'
        );
        unset($this->session->data['cpoc_test'][$store]);
        $this->session->data['cpoc_store_notice'][$store] = $this->languages->labels['testAccepted'] . ' ' . $receipt;
    }
}
