<?php
/**
 * Copyright (c) 2026 CAR SOLUTIONS NETWORK SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
declare(strict_types=1);

use CloudPrint\Connector;
use CloudPrint\Failure;
use CloudPrint\Languages;
use CloudPrint\OrderContext;
use CloudPrint\OrderPrinting;
use CloudPrint\PackingSlip;
use CloudPrint\Pdf;
use CloudPrint\Settings;
use CloudPrint\Storage;
use CloudPrint\Transport;

class ControllerExtensionModuleCloudprint extends Controller
{
    private const ROUTE = 'extension/module/cloudprint';

    private Storage $storage;
    private Languages $languages;
    private Connector $connector;
    private bool $demo;

    public function __construct(Registry $registry)
    {
        parent::__construct($registry);
        $this->storage = new Storage($this->db);
        $this->languages = new Languages(
            $this->session->data['cpoc_ui'] ?? $_COOKIE['cpoc_ui'] ?? 'auto',
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
            (string) $this->config->get('config_admin_language')
        );

        $this->demo = getenv('CPOC_MODE') === 'demo';
        $http = new Transport();
        $this->connector = new Connector(
            $http,
            (string) getenv('CPOC_PUBLIC_URL'),
            (string) getenv('CPOC_CONNECTOR_API'),
            $this->demo,
            (string) getenv('CPOC_API_URL'),
            (string) getenv('CPOC_ACCOUNT_URL'),
        );
    }

    public function install(): void
    {
        $this->requireRight('modify', 'extension/extension/module');
        $this->storage->install();
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('cpoc_order');
        $this->model_setting_event->addEvent('cpoc_order', 'admin/view/sale/order_info/after', self::ROUTE . '/button');
    }

    public function uninstall(): void
    {
        $this->requireRight('modify', 'extension/extension/module');
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('cpoc_order');
    }

    public function button(&$route, &$data, &$output): void
    {
        if (!$this->user->hasPermission('access', self::ROUTE) || !$this->user->hasPermission('access', 'sale/order')) {
            return;
        }

        $id = (int) $this->request->get['order_id'];
        $link = $this->load->view(self::ROUTE . '_button', [
            'url' => $this->link('order', ['order_id' => $id]),
            'receipt' => $this->storage->receipt($id),
            'l' => $this->languages->labels,
        ]);
        $output = preg_replace_callback('/<div class="pull-right">/', static fn ($m) => $m[0] . $link, $output, 1);
    }

    public function index(): void
    {
        $data = [];
        try {
            $this->requireRight('modify', self::ROUTE);
            $store = filter_var($this->request->get['store_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($store === false) {
                throw new Failure('forbidden');
            }
            $data = $this->storeLinks($store);
            $settings = new Settings(
                $this->storage,
                $this->connector,
                $this->languages,
                new Pdf(),
                $this->session
            );
            $post = $this->request->server['REQUEST_METHOD'] === 'POST';
            $config = $post ? $this->storage->config($store) : $settings->load($store);
            $language = $this->paperLanguage($store, $config);

            if ($post) {
                $flow = $settings->submit($store, $config, $language, $this->request->post);
                if ($flow === null) {
                    $this->response->redirect($data['action']);
                    return;
                }
                $this->screen($data + $flow);
                return;
            }

            $data += $settings->form($store, $config, $language);
            $data['packs'] = $this->languages->packs();
            $data['store_language'] = $this->paperLanguage($store, []);
            $data['config'] = $this->viewConfig($config);
            if (isset($config['link'])) {
                $data['printers'] = $this->connector->client($config['link'])->printers();
            }
        } catch (Throwable $error) {
            $data['error'] = $this->message($error);
        }
        $this->screen($data);
    }

    public function order(): void
    {
        $data = ['is_order' => true];
        try {
            $context = $this->orderContext();
            $data['number'] = $context->orderId;
            $data['action'] = $this->link('send', ['order_id' => $context->orderId]);
            if ($this->user->hasPermission('modify', self::ROUTE)) {
                $data['settings'] = $this->link('', ['store_id' => $context->storeId]);
            }
            $data['config'] = $this->viewConfig($context->config);
            $language = $this->paperLanguage($context->storeId, $context->config);
            $data += $this->printing()->prepare($context, $language);
            $data['pdf'] = $this->link('file', ['order_id' => $context->orderId, 'preview' => $data['token']]);
            if ($context->link) {
                $printers = $this->connector->client($context->link)->printers();
                if ($data['pending'] !== '' && !isset($printers[$data['pending']])) {
                    throw new Failure('retryOriginal');
                }
                $data['printers'] = $printers;
                $data['missing_printer'] = $data['pending'] === '' && $data['config']['printer'] !== ''
                    && !isset($printers[$data['config']['printer']]);
            }
        } catch (Throwable $error) {
            $data['error'] = $this->message($error);
        }
        $this->screen($data);
    }

    public function file(): void
    {
        try {
            $context = $this->orderContext();
            $preview = $this->storage->preview($context, $this->request->get['preview'] ?? '');
            $this->response->addHeader('Cache-Control: no-store');
            $this->response->addHeader('Content-Type: application/pdf');
            $this->response->addHeader('X-Content-Type-Options: nosniff');
            $this->response->setOutput($preview['pdf']);
        } catch (Throwable $error) {
            $this->screen(['is_order' => true, 'error' => $this->message($error)]);
        }
    }

    public function send(): void
    {
        try {
            if ($this->request->server['REQUEST_METHOD'] !== 'POST') {
                throw new Failure('postOnly');
            }
            $context = $this->orderContext();
            $post = $this->request->post;
            $this->printing()->send($context, $post['preview'] ?? '', $post['printer'] ?? '', $post['repeat'] ?? '');
            $this->response->redirect($this->link('order', ['order_id' => $context->orderId]));
        } catch (Throwable $error) {
            $data = ['is_order' => true, 'error' => $this->message($error)];
            if (isset($context)) {
                $data['number'] = $context->orderId;
                $data['reopen'] = $this->link('order', ['order_id' => $context->orderId]);
            }
            $this->screen($data);
        }
    }

    private function orderContext(): OrderContext
    {
        $this->requireRight('access', self::ROUTE);
        $this->requireRight('access', 'sale/order');
        $id = filter_var($this->request->get['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            throw new Failure('missingOrder');
        }
        $this->load->model('sale/order');
        $order = $this->model_sale_order->getOrder($id);
        if (!$order) {
            throw new Failure('missingOrder');
        }

        $store = (int) $order['store_id'];
        if ($store !== 0) {
            $this->load->model('setting/store');
            if (!$this->model_setting_store->getStore($store)) {
                throw new Failure('forbidden');
            }
        }

        $config = $this->storage->config($store);
        return new OrderContext($order, (int) $this->user->getId(), $config);
    }

    private function printing(): OrderPrinting
    {
        return new OrderPrinting($this->storage, $this->connector, new PackingSlip($this->registry, new Pdf()));
    }

    private function storeLinks(int $store): array
    {
        $this->load->model('setting/store');
        $stores = [0 => (string) $this->config->get('config_name')];
        foreach ($this->model_setting_store->getStores() as $row) {
            $stores[(int) $row['store_id']] = $row['name'];
        }
        if (!isset($stores[$store])) {
            throw new Failure('forbidden');
        }

        $links = [];
        foreach (array_keys($stores) as $id) {
            $links[$id] = $this->link('', ['store_id' => $id]);
        }
        return ['stores' => $stores, 'storeLinks' => $links, 'store_id' => $store, 'action' => $links[$store]];
    }

    private function paperLanguage(int $store, array $config): string
    {
        $this->load->model('setting/setting');
        $default = $this->model_setting_setting->getSettingValue('config_language', $store);
        return $this->languages->paper($config['language'] ?? '', $default ?: $this->config->get('config_language'));
    }

    private function viewConfig(array $config): array
    {
        return [
            'link' => array_intersect_key($config['link'] ?? [], ['name' => true]),
            'printer' => $config['printer'] ?? '',
            'language' => $config['language'] ?? '',
        ];
    }

    private function link(string $method, array $params): string
    {
        $params['user_token'] = $this->session->data['user_token'];
        $route = self::ROUTE . ($method ? '/' . $method : '');
        return html_entity_decode($this->url->link($route, http_build_query($params), true), ENT_QUOTES);
    }

    private function requireRight(string $right, string $route): void
    {
        if (!$this->user->hasPermission($right, $route)) {
            throw new Failure('forbidden');
        }
    }

    private function message(Throwable $error): string
    {
        if ($error instanceof Failure) {
            $message = $this->languages->labels[$error->label];
            return $message . ($error->detail === '' ? '' : ' · ' . $error->detail);
        }

        // OpenCart database exceptions can include the entire SQL statement and PDF.
        $this->log->write('CloudPrint: ' . get_class($error) . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
        return $this->languages->labels['unexpected'];
    }

    private function screen(array $data): void
    {
        $this->document->setTitle('CloudPrint · OpenCart');
        foreach (['header', 'column_left', 'footer'] as $name) {
            $data[$name] = $this->load->controller('common/' . $name);
        }
        $data['l'] = $this->languages->labels;
        $data['demo'] = $this->demo;
        $data['languages'] = Languages::NAMES;
        $data['ui'] = $this->languages->preference;
        $data['current_ui'] = $this->languages->current;
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->addHeader('Referrer-Policy: strict-origin-when-cross-origin');
        $this->response->setOutput($this->load->view(self::ROUTE, $data));
    }
}
