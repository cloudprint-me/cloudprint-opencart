<?php
declare(strict_types=1);

namespace CloudPrint;

final class Storage
{
    private const STORES = DB_PREFIX . 'cpoc_store';
    private const PREVIEWS = DB_PREFIX . 'cpoc_preview';
    private const JOBS = DB_PREFIX . 'cpoc_job';

    public function __construct(private \DB $db)
    {
    }

    public function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function install(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::STORES . ' (
            store_id INT PRIMARY KEY, config TEXT NOT NULL
        ) ENGINE=InnoDB');
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::PREVIEWS . ' (
            token CHAR(36) PRIMARY KEY, order_id INT NOT NULL, user_id INT NOT NULL, store_id INT NOT NULL,
            link_id CHAR(48) NOT NULL, account VARCHAR(200) NOT NULL, language VARCHAR(64) NOT NULL,
            receipt CHAR(36) NOT NULL, job_token CHAR(36) NOT NULL, pdf MEDIUMBLOB NOT NULL,
            created DATETIME NOT NULL, INDEX(created)
        ) ENGINE=InnoDB');
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::JOBS . ' (
            order_id INT PRIMARY KEY, store_id INT NOT NULL, user_id INT NOT NULL, token CHAR(36) NOT NULL,
            account VARCHAR(200) NOT NULL, printer CHAR(36) NOT NULL, language VARCHAR(64) NOT NULL,
            pdf MEDIUMBLOB NOT NULL, receipt CHAR(36) NOT NULL
        ) ENGINE=InnoDB');
    }

    public function config(int $store): array
    {
        $row = $this->db->query('SELECT config FROM ' . self::STORES . " WHERE store_id=$store")->row;
        return $row ? json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function save(int $store, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }

        $old = $this->quote(json_encode($before, JSON_THROW_ON_ERROR));
        $new = $this->quote(json_encode($after, JSON_THROW_ON_ERROR));
        $table = self::STORES;
        $this->db->query("INSERT INTO $table (store_id,config) VALUES ($store,'[]')
            ON DUPLICATE KEY UPDATE store_id=store_id");
        $this->db->query("UPDATE $table SET config=$new WHERE store_id=$store AND BINARY config=$old");
        if (!$this->db->countAffected()) {
            throw new Failure('stale');
        }
    }

    public function receipt(int $order): string
    {
        return $this->db->query('SELECT receipt FROM ' . self::JOBS . " WHERE order_id=$order")->row['receipt'] ?? '';
    }

    public function job(int $order): array
    {
        return $this->db->query('SELECT * FROM ' . self::JOBS . " WHERE order_id=$order")->row;
    }

    public function createPreview(
        OrderContext $context,
        string $pdf,
        string $language,
        string $receipt,
        ?string $pendingKey,
    ): string {
        if (!str_starts_with($pdf, '%PDF-') || strlen($pdf) > 16777215) {
            throw new Failure('invalidPdf');
        }

        $token = $this->newKey();
        $this->db->query('DELETE FROM ' . self::PREVIEWS . ' WHERE created <= NOW() - INTERVAL 30 MINUTE');
        $this->db->query('INSERT INTO ' . self::PREVIEWS . ' SET created=NOW()'
            . ", order_id=$context->orderId, store_id=$context->storeId, user_id=$context->userId"
            . ', account=' . $this->quote($context->account)
            . ', link_id=' . $this->quote($context->link['id'] ?? '')
            . ', language=' . $this->quote($language)
            . ', receipt=' . $this->quote($receipt)
            . ', token=' . $this->quote($token)
            . ', job_token=' . $this->quote($pendingKey ?? $token)
            . ', pdf=' . $this->quote($pdf));
        return $token;
    }

    public function preview(OrderContext $context, string $token): array
    {
        $row = $this->db->query('SELECT pdf, language, receipt, job_token FROM ' . self::PREVIEWS
            . " WHERE order_id=$context->orderId AND user_id=$context->userId AND store_id=$context->storeId"
            . ' AND BINARY account=' . $this->quote($context->account)
            . ' AND BINARY link_id=' . $this->quote($context->link['id'] ?? '')
            . ' AND BINARY token=' . $this->quote($token)
            . ' AND created > NOW() - INTERVAL 30 MINUTE')->row;
        if (!$row) {
            throw new Failure('previewExpired');
        }
        return $row;
    }

    // Serialize the decision to release a rejected first attempt with any parallel retry.
    // The durable job must be committed before sending, so no open transaction spans HTTP.
    public function withOrderLock(int $order, callable $send): void
    {
        $key = hash('sha256', DB_DATABASE . ':' . self::JOBS . ':' . $order);
        $lock = $this->db->query("SELECT GET_LOCK('$key', 0) AS acquired")->row;
        if ((int) $lock['acquired'] !== 1) {
            throw new Failure('unavailable');
        }

        try {
            $send();
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('$key')");
        }
    }

    public function assertCurrent(OrderContext $context): void
    {
        $row = $this->db->query('SELECT s.config FROM `' . DB_PREFIX . 'order` o'
            . ' JOIN ' . self::STORES . ' s ON s.store_id=o.store_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'store t ON t.store_id=o.store_id'
            . " WHERE o.order_id=$context->orderId AND o.store_id=$context->storeId"
            . ' AND (o.store_id=0 OR t.store_id IS NOT NULL)')->row;
        $config = $row ? json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR) : [];
        if (($config['link'] ?? null) !== $context->link) {
            throw new Failure('previewExpired');
        }
    }

    public function reserve(OrderContext $context, string $token, string $printer, array $preview): array
    {
        $table = self::JOBS;
        $values = $this->jobValues([
            'store_id' => $context->storeId,
            'user_id' => $context->userId,
            'receipt' => '',
            'token' => $token,
            'account' => $context->account,
            'printer' => $printer,
            'language' => $preview['language'],
            'pdf' => $preview['pdf'],
        ]);

        if ($preview['receipt'] === '') {
            $this->db->query("INSERT INTO $table SET order_id=$context->orderId, $values");
        } else {
            $this->db->query("UPDATE $table SET $values WHERE order_id=$context->orderId AND BINARY receipt="
                . $this->quote($preview['receipt']));
            if (!$this->db->countAffected()) {
                throw new Failure('previewExpired');
            }
        }

        return $this->job($context->orderId);
    }

    public function reject(int $order, string $token, array $previous): void
    {
        $table = self::JOBS;
        $sql = $previous ? "UPDATE $table SET " . $this->jobValues($previous) : "DELETE FROM $table";
        $this->db->query($sql . " WHERE order_id=$order AND receipt='' AND token=" . $this->quote($token));
    }

    private function jobValues(array $job): string
    {
        $values = [];
        foreach (['store_id', 'user_id', 'receipt', 'token', 'account', 'printer', 'language', 'pdf'] as $name) {
            $values[] = $name . '=' . $this->quote((string) $job[$name]);
        }
        return implode(', ', $values);
    }

    public function accept(int $order, string $token, string $receipt): void
    {
        $this->db->query('UPDATE ' . self::JOBS . ' SET receipt=' . $this->quote($receipt)
            . ", pdf='' WHERE order_id=$order AND receipt='' AND token=" . $this->quote($token));
    }

    private function quote(string $value): string
    {
        return "'" . $this->db->escape($value) . "'";
    }
}
