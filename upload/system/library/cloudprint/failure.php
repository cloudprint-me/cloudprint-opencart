<?php
declare(strict_types=1);

namespace CloudPrint;

/** Only localized, explicitly chosen messages may cross the admin boundary. */
final class Failure extends \RuntimeException
{
    public function __construct(
        public readonly string $label,
        public readonly string $detail = '',
        int $status = 0,
        public readonly bool $rejected = false,
    ) {
        parent::__construct($label, $status);
    }
}
