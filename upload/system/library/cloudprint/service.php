<?php
declare(strict_types=1);

namespace CloudPrint;

final class Service
{
    private const UUID = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD';

    public function __construct(private Transport $http, private string $origin, private string $token)
    {
    }

    public function printers(): array
    {
        $url = $this->origin . '/api/v1/printers?limit=100';
        $printers = [];
        $seen = [];
        $cursor = null;

        do {
            $page = $this->http->request($url . ($cursor === null ? '' : '&cursor=' . rawurlencode($cursor)), $this->token);
            if (!is_array($page['printers'] ?? null) || !array_is_list($page['printers'])
                || !array_key_exists('next_cursor', $page)
            ) {
                throw new Failure('unavailable');
            }
            foreach ($page['printers'] as $item) {
                $id = $item['printer_id'] ?? null;
                if (!is_string($id) || !preg_match(self::UUID, $id) || !is_string($item['name'] ?? null)
                    || !in_array($item['status'] ?? '', ['online', 'offline', 'unknown'], true)
                    || !is_string($item['agent_name'] ?? '')
                ) {
                    throw new Failure('unavailable');
                }

                $printers[strtolower($id)] = $item;
            }

            $cursor = $page['next_cursor'];
            if ($cursor !== null) {
                if (!is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                    throw new Failure('unavailable');
                }
                $seen[$cursor] = true;
            }
        } while ($cursor !== null);

        return $printers;
    }

    public function dispatch(string $key, string $printer, string $pdf, string $filename): string
    {
        $response = $this->http->request($this->origin . '/api/v1/print-jobs/from-base64', $this->token, [
            'printer_id' => $printer,
            'document_base64' => base64_encode($pdf),
            'document_format' => 'pdf',
            'document_filename' => $filename,
            'intent' => 'packing_slip',
            'copies' => 1,
            'orientation' => 'portrait',
            'media_width_mm' => 210,
            'media_height_mm' => 297,
        ], $key, expectedStatus: 201);

        $receipt = $response['print_job_id'] ?? null;
        $acceptedPrinter = $response['printer_id'] ?? null;
        if (!is_string($receipt) || !preg_match(self::UUID, $receipt)
            || !is_string($acceptedPrinter) || strcasecmp($acceptedPrinter, $printer) !== 0
        ) {
            throw new Failure('jobReceipt');
        }

        return $receipt;
    }
}
