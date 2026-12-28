<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Subscription;

/** Something in WHMCS that is paid again and again: a service, an addon or a domain. */
final class Renewable
{
    public function __construct(
        /** service_12, addon_3 or domain_7, the same as InvoiceLine::$key. */
        public readonly string $key,
        public readonly string $name,
        /** Price of the next periods. */
        public readonly float $amount,
        /** Length of a period in months; 0 when it isn't recurring. */
        public readonly int $months,
        public readonly string $nextDue,
        public readonly string $subscriptionId,
        /** False when it was cancelled or won't be renewed. */
        public readonly bool $stays,
    ) {
    }

    /** @return array{interval:string,frequency:int} */
    public static function cycle(int $months): array
    {
        return $months % 12 === 0
            ? ['interval' => 'year', 'frequency' => intdiv($months, 12)]
            : ['interval' => 'month', 'frequency' => $months];
    }
}
