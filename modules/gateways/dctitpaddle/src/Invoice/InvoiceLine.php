<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Invoice;

final class InvoiceLine
{
    /** @param string $key service_12, addon_3, domain_7, or item_99 for anything else. */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public float $amount,
        public readonly string $type,
    ) {
    }
}
