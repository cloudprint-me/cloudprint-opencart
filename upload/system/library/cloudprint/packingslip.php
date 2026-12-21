<?php
declare(strict_types=1);

namespace CloudPrint;

final class PackingSlip
{
    public function __construct(private \Registry $registry, private Pdf $pdf)
    {
    }

    public function render(array $order, string $language): string
    {
        $id = (int) $order['order_id'];
        if (!$order['shipping_code']) {
            throw new Failure('missingShipping', '#' . $id);
        }

        $loader = $this->registry->get('load');
        $loader->model('catalog/product');
        $products = $this->registry->get('model_catalog_product');
        foreach ($this->registry->get('model_sale_order')->getOrderProducts($id) as $line) {
            if (!$products->getProduct($line['product_id'])) {
                throw new Failure('missingProduct', '#' . $id . ' · ' . $line['name']);
            }
        }

        $paper = new \Language($language);
        $paper->load($language);
        $original = $this->registry->get('language');
        $response = $this->registry->get('response');
        $request = $this->registry->get('request');
        $single = clone $request;
        // Core shipping() prioritizes POST selected over GET order_id.
        unset($single->post['selected']);
        $single->get['order_id'] = $id;
        $this->registry->set('language', $paper);
        $this->registry->set('request', $single);
        $this->registry->set('response', new \Response());
        try {
            $loader->controller('sale/order/shipping');
            $html = $this->registry->get('response')->getOutput();
        } finally {
            $this->registry->set('language', $original);
            $this->registry->set('request', $request);
            $this->registry->set('response', $response);
        }

        return $this->pdf->render((string) $html, $language);
    }
}
