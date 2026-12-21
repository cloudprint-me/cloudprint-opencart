<?php
declare(strict_types=1);

namespace CloudPrint;

final class Transport
{
    public function request(
        string $url,
        string $secret,
        ?array $payload = null,
        string $key = '',
        int $expectedStatus = 200,
    ): array {
        if ($secret === '' || preg_match('/[\x00-\x20\x7f]/', $secret . $key)) {
            throw new Failure('connectPrinter');
        }

        $headers = ['Authorization: Bearer ' . $secret, 'Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
        ];

        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }

        if ($key !== '') {
            $headers[] = 'Idempotency-Key: ' . $key;
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [CURLOPT_HTTPHEADER => $headers]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if (!is_string($body)) {
            throw new Failure('unavailable');
        }

        $data = json_decode($body, true);
        if ($status !== $expectedStatus) {
            $rejected = $key !== '' && is_array($data) && $this->isRejection($status, $data);
            throw new Failure($rejected ? 'rejected' : 'unavailable', 'HTTP ' . $status, $status, $rejected);
        }
        if (!is_array($data)) {
            throw new Failure('unavailable');
        }

        return $data;
    }

    private function isRejection(int $status, array $response): bool
    {
        if (!is_string($response['error'] ?? null) || $response['error'] === '') {
            return false;
        }
        // OAuth errors only require the error field.
        if (in_array($status, [401, 403], true)) {
            return true;
        }
        if (!is_string($response['error_code'] ?? null) || !is_string($response['message'] ?? null)) {
            return false;
        }

        // A 409 may also be an idempotency conflict, so only release a known route rejection.
        return in_array($status, [400, 413, 415, 422, 429], true)
            || ($status === 409 && ($response['details']['reason'] ?? '') === 'missing_pdf_renderer');
    }
}
