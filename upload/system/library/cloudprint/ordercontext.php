<?php
declare(strict_types=1);

namespace CloudPrint;

final class OrderContext
{
    public readonly int $orderId;
    public readonly int $storeId;
    public readonly string $account;
    public readonly array $link;

    public function __construct(
        public readonly array $order,
        public readonly int $userId,
        public readonly array $config,
    ) {
        $this->orderId = (int) $order['order_id'];
        $this->storeId = (int) $order['store_id'];
        $this->link = $config['link'] ?? [];
        $this->account = hash('sha256', ($this->link['route'] ?? '') . "\n" . ($this->link['account'] ?? ''));
    }

    public function checkPending(array $job): void
    {
        if ($job['account'] !== $this->account || (int) $job['store_id'] !== $this->storeId) {
            throw new Failure('otherAccount');
        }
        if ((int) $job['user_id'] !== $this->userId) {
            throw new Failure('pendingUser');
        }
    }
}
