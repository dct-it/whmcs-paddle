<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use WHMCS\Database\Capsule;

final class Transactions
{
    /** Made in Paddle, waiting for the customer. */
    public const OPEN = 'open';
    /** Paid; the payment is being added to the invoice right now. */
    public const CREDITING = 'crediting';
    /** Paid and on the invoice. */
    public const SETTLED = 'settled';
    public const CANCELLED = 'cancelled';
    /** Paid, but it could not be put on an invoice. Staff know about it. */
    public const UNMATCHED = 'unmatched';

    public function __construct(private readonly string $environment)
    {
    }

    public function find(string $transactionId): ?object
    {
        return Capsule::table(Migrator::TRANSACTIONS)->where('transaction_id', $transactionId)->first();
    }

    /** The payment of this invoice that the customer can still complete. */
    public function openFor(int $invoiceId): ?object
    {
        return $this->mine()->where('invoice_id', $invoiceId)
            ->where('state', self::OPEN)->orderByDesc('id')->first();
    }

    /** Paid already, and on its way to the invoice. That takes a few seconds. */
    public function isBeingAdded(int $invoiceId): bool
    {
        return $this->mine()->where('invoice_id', $invoiceId)->where('state', self::CREDITING)->exists();
    }

    /** @return object[] Without those of a subscription: only Paddle can cancel them. */
    public function allOpenFor(int $invoiceId): array
    {
        return $this->mine()->where('invoice_id', $invoiceId)->where('state', self::OPEN)
            ->where('kind', '!=', 'renewal')->get()->all();
    }

    /** @return object[] Newest first. */
    public function forInvoice(int $invoiceId): array
    {
        return Capsule::table(Migrator::TRANSACTIONS)->where('invoice_id', $invoiceId)
            ->orderByDesc('id')->get()->all();
    }

    public function save(string $transactionId, array $values): void
    {
        $now    = date('Y-m-d H:i:s');
        $exists = $this->find($transactionId) !== null;

        if ($exists) {
            Capsule::table(Migrator::TRANSACTIONS)->where('transaction_id', $transactionId)
                ->update($values + ['updated_at' => $now]);

            return;
        }

        Capsule::table(Migrator::TRANSACTIONS)->insert($values + [
            'transaction_id' => $transactionId,
            'environment'    => $this->environment,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
    }

    /**
     * Payments that may be paid without us knowing: open ones of the last days,
     * and ones where adding the payment was interrupted.
     *
     * @return object[]
     */
    public function toCheck(int $limit): array
    {
        return $this->mine()
            ->whereIn('state', [self::OPEN, self::CREDITING])
            ->where('updated_at', '<', date('Y-m-d H:i:s', time() - 600))
            ->where('created_at', '>', date('Y-m-d H:i:s', time() - 14 * 86400))
            ->where(static function ($query): void {
                $query->whereNull('checked_at')->orWhere('checked_at', '<', date('Y-m-d H:i:s', time() - 3600));
            })
            ->orderBy('checked_at')->limit($limit)->get()->all();
    }

    private function mine()
    {
        return Capsule::table(Migrator::TRANSACTIONS)->where('environment', $this->environment);
    }
}
