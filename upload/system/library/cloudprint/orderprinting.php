<?php
declare(strict_types=1);

namespace CloudPrint;

final class OrderPrinting
{
    public function __construct(
        private Storage $storage,
        private Connector $connector,
        private PackingSlip $slip,
    ) {
    }

    public function prepare(OrderContext $context, string $language): array
    {
        $job = $this->storage->job($context->orderId);
        $receipt = $job['receipt'] ?? '';
        $pending = '';
        $pendingKey = null;
        if ($job && $receipt === '') {
            $context->checkPending($job);
            $pdf = $job['pdf'];
            $pending = $job['printer'];
            $pendingKey = $job['token'];
            $language = $job['language'];
        } else {
            $pdf = $this->slip->render($context->order, $language);
        }

        return [
            'receipt' => $receipt,
            'pending' => $pending,
            'actual' => $language,
            'token' => $this->storage->createPreview($context, $pdf, $language, $receipt, $pendingKey),
        ];
    }

    public function send(OrderContext $context, string $token, string $printer, string $repeat): void
    {
        $this->storage->withOrderLock($context->orderId, function () use ($context, $token, $printer, $repeat): void {
            $this->dispatch($context, $token, $printer, $repeat);
        });
    }

    private function dispatch(OrderContext $context, string $token, string $printer, string $repeat): void
    {
        $preview = $this->storage->preview($context, $token);
        $previous = $this->storage->job($context->orderId);
        if ($preview['receipt'] !== $repeat) {
            throw new Failure('previewExpired');
        }

        // Reopened previews have their own expiry and URL but refer to the same operation.
        $sameJob = $preview['job_token'] === ($previous['token'] ?? null);
        $pending = $previous && $previous['receipt'] === '';
        if ($pending) {
            $context->checkPending($previous);
            if (!$sameJob || $previous['printer'] !== $printer) {
                throw new Failure('retryOriginal');
            }
        } elseif ($sameJob) {
            return;
        } elseif ($preview['job_token'] !== $token || $repeat !== ($previous['receipt'] ?? '')) {
            throw new Failure('previewExpired');
        }

        $client = $this->connector->client($context->link);
        if (!$pending && !isset($client->printers()[$printer])) {
            throw new Failure('accountPrinter');
        }

        // Recheck the order and connection after all remote preflight requests.
        $this->storage->assertCurrent($context);
        $job = $pending ? $previous : $this->storage->reserve($context, $token, $printer, $preview);
        if (!$job || $job['token'] !== $preview['job_token'] || !hash_equals($job['pdf'], $preview['pdf'])) {
            throw new Failure('retryOriginal');
        }

        try {
            $receipt = $client->dispatch(
                $job['token'],
                $job['printer'],
                $job['pdf'],
                'packing-slip-' . $context->orderId . '.pdf'
            );
        } catch (Failure $failure) {
            // A later rejection never rules out acceptance of an earlier request.
            if (!$pending && $failure->rejected) {
                $this->storage->reject($context->orderId, $token, $previous);
            }
            throw $failure;
        }

        $this->storage->accept($context->orderId, $job['token'], $receipt);
    }
}
