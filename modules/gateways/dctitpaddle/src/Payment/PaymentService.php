<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Payment;

use DCTIT\Paddle\Api\ApiException;
use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Customer\CustomerService;
use DCTIT\Paddle\Invoice\InvoiceService;
use DCTIT\Paddle\Storage\Transactions;
use DCTIT\Paddle\Subscription\SubscriptionService;
use DCTIT\Paddle\Support\Lock;
use DCTIT\Paddle\Support\Logger;

final class PaymentService
{
    /** Answers of settle(). */
    public const PAID    = 'paid';
    public const WAITING = 'waiting';
    public const NONE    = 'none';

    public function __construct(
        private readonly PaddleApi $api,
        private readonly CustomerService $customers,
        private readonly InvoiceService $invoices,
        private readonly Transactions $transactions,
        private readonly SubscriptionService $subscriptions,
        private readonly Logger $logger,
    ) {
        $subscriptions->settleWith($this->settle(...));
    }

    /**
     * The Paddle payment for this invoice, ready to open. An invoice has one
     * open payment at most: a second click gets the same one, updated when the
     * invoice or the client's details have changed.
     *
     * @param bool $automatic Also pay the next periods, with a subscription.
     * @throws PaymentException
     */
    public function start(int $invoiceId, bool $automatic = false): string
    {
        return Lock::run('invoice_' . $invoiceId, function () use ($invoiceId, $automatic): string {
            $invoice = $this->payable($invoiceId);

            if ($this->transactions->isBeingAdded($invoiceId)) {
                throw new PaymentException('payment_in_progress');
            }

            $running = $this->subscriptions->forInvoice($invoiceId);

            if ($running !== null && ($overdue = $this->overdueCharge($invoice, $running)) !== null) {
                return $overdue;
            }

            $covers = $automatic ? $this->subscriptions->plan($invoiceId) : [];

            if ($automatic && $covers === []) {
                throw new PaymentException('auto_not_possible');
            }

            $open = $this->transactions->openFor($invoiceId);

            if ($open !== null) {
                $status = $this->paddleStatus($open->transaction_id);

                if (in_array($status, ['paid', 'completed'], true)) {
                    throw new PaymentException('payment_in_progress');
                }

                if (!in_array($status, ['draft', 'ready'], true)) {
                    $this->transactions->save($open->transaction_id, ['state' => Transactions::CANCELLED]);
                    $open = null;
                }
            }

            try {
                return $this->make($invoice, $this->customers->ensure((int) $invoice->userid), $open, $covers);
            } catch (ApiException $e) {
                if (!$e->isStaleReference()) {
                    throw $e;
                }

                // A saved customer or address was removed in Paddle. Once more, with new ones.
                return $this->make($invoice, $this->customers->ensure((int) $invoice->userid, true), null, $covers);
            }
        });
    }

    /**
     * The invoice belongs to an automatic payment. If that failed, the customer
     * pays the overdue charge itself: a separate payment would not stop Paddle
     * from trying the card again.
     */
    private function overdueCharge(object $invoice, object $subscription): ?string
    {
        if ($subscription->status !== 'past_due') {
            if ($subscription->next_billed_at !== null && strtotime($subscription->next_billed_at . ' UTC') < time() + 3600) {
                throw new PaymentException('auto_very_soon');
            }

            return null;
        }

        $id = $this->subscriptions->cardTransaction($subscription->subscription_id);
        $this->transactions->save($id, [
            'invoice_id'      => (int) $invoice->id,
            'client_id'       => (int) $invoice->userid,
            'state'           => Transactions::OPEN,
            'kind'            => 'renewal',
            'subscription_id' => $subscription->subscription_id,
            'amount'          => (float) $subscription->amount,
            'currency'        => Settings::CURRENCY,
        ]);

        return $id;
    }

    private function payable(int $invoiceId): object
    {
        $invoice = $this->invoices->find($invoiceId);

        if ($invoice === null || $invoice->status !== 'Unpaid') {
            throw new PaymentException('not_payable');
        }

        if ($this->invoices->currency($invoice) !== Settings::CURRENCY) {
            throw new PaymentException('wrong_currency');
        }

        if ($this->invoices->outstanding($invoice) <= 0) {
            throw new PaymentException('not_payable');
        }

        return $invoice;
    }

    /**
     * @param array{customer:string,address:?string,business:?string} $who
     * @param array<string,\DCTIT\Paddle\Subscription\Renewable> $covers Empty for a single payment.
     */
    private function make(object $invoice, array $who, ?object $open, array $covers): string
    {
        $invoiceId = (int) $invoice->id;
        $amount    = $this->invoices->outstanding($invoice);
        $lines     = $this->invoices->lines($invoiceId);
        [$items, $discount] = $covers === []
            ? [ItemBuilder::once($invoiceId, $lines, $amount), 0]
            : ItemBuilder::automatic($invoiceId, $lines, $covers, $amount);
        $body = [
            'items'         => $items,
            'discount'      => $discount === 0 ? null : [
                'description' => 'First payment of invoice ' . $invoiceId,
                'type'        => 'flat',
                'amount'      => (string) $discount,
                'recur'       => false,
            ],
            'customer_id'   => $who['customer'],
            'address_id'    => $who['address'],
            'business_id'   => $who['business'],
            'currency_code' => Settings::CURRENCY,
        ];
        $fingerprint = sha1((string) json_encode($body));

        if ($open !== null && $open->fingerprint === $fingerprint) {
            return $open->transaction_id;
        }

        $body += [
            'collection_mode' => 'automatic',
            'custom_data'     => ['invoice_id' => (string) $invoiceId, 'client_id' => (string) $invoice->userid],
        ];

        $id = $open !== null
            ? (string) $this->api->call('PATCH', '/transactions/' . $open->transaction_id, $body)['data']['id']
            : (string) $this->api->call('POST', '/transactions', $body)['data']['id'];

        $this->transactions->save($id, [
            'invoice_id'  => $invoiceId,
            'client_id'   => (int) $invoice->userid,
            'state'       => Transactions::OPEN,
            'kind'        => $covers === [] ? 'once' : 'auto',
            'covers'      => $covers === [] ? null : json_encode(array_keys($covers)),
            'fingerprint' => $fingerprint,
            'amount'      => $amount,
            'currency'    => Settings::CURRENCY,
        ]);

        return $id;
    }

    private function paddleStatus(string $transactionId): string
    {
        try {
            return (string) ($this->api->call('GET', '/transactions/' . $transactionId)['data']['status'] ?? '');
        } catch (ApiException $e) {
            if ($e->status === 404) {
                return '';
            }

            throw $e;
        }
    }

    /**
     * Add the payment to its invoice, if Paddle says it is completed.
     *
     * The webhook, the returning customer and the cron all come here. Only
     * Paddle's own answer counts: that somebody came back from the payment
     * window is no proof of anything.
     *
     * @param array|null $transaction From a checked webhook. Null: ask Paddle.
     */
    public function settle(string $transactionId, ?array $transaction = null): string
    {
        $transaction ??= $this->api->call('GET', '/transactions/' . $transactionId)['data'];

        if ($this->transactions->find($transactionId) !== null) {
            $this->transactions->save($transactionId, ['checked_at' => date('Y-m-d H:i:s')]);
        }

        // A payment of 0.00 only changes the card of a subscription.
        if ((string) ($transaction['details']['totals']['total'] ?? '') === '0') {
            if (($transaction['status'] ?? '') === 'completed' && !empty($transaction['subscription_id'])) {
                $this->subscriptions->rememberCard((string) $transaction['subscription_id'], $transaction);
            }

            return self::NONE;
        }

        return match ($transaction['status'] ?? '') {
            'completed'      => Lock::run('settle_' . $transactionId, fn (): string => $this->credit($transaction)),
            'paid', 'billed' => self::WAITING,
            'canceled'       => $this->markCancelled($transactionId),
            default          => self::NONE,
        };
    }

    private function markCancelled(string $transactionId): string
    {
        $row = $this->transactions->find($transactionId);

        if ($row !== null && $row->state === Transactions::OPEN) {
            $this->transactions->save($transactionId, ['state' => Transactions::CANCELLED]);
        }

        return self::NONE;
    }

    private function credit(array $transaction): string
    {
        $id  = (string) $transaction['id'];
        $row = $this->transactions->find($id);

        if ($row !== null && in_array($row->state, [Transactions::SETTLED, Transactions::UNMATCHED], true)) {
            return self::PAID;
        }

        $totals = $transaction['details']['totals'] ?? [];
        // The part for the invoice. Paddle adds VAT on top and pays it to the
        // tax office itself, so it never goes into WHMCS.
        $amount = ItemBuilder::money((int) ($totals['total'] ?? 0) - (int) ($totals['tax'] ?? 0));
        $facts  = [
            'amount'   => $amount,
            'tax'      => ItemBuilder::money($totals['tax'] ?? 0),
            'charged'  => ItemBuilder::money($totals['total'] ?? 0),
            'fee'      => ItemBuilder::money($totals['fee'] ?? 0),
            'currency' => (string) ($transaction['currency_code'] ?? ''),
        ];
        $subscriptionId = (string) ($transaction['subscription_id'] ?? '');

        if ($subscriptionId !== '') {
            $facts += ['subscription_id' => $subscriptionId, 'kind' => $row->kind ?? 'renewal'];
        }

        $expected = $row !== null ? (float) $row->amount : null;
        $invoice  = $this->invoiceOf($transaction, $row);

        if ($invoice === null || $facts['currency'] !== $this->invoices->currency($invoice)) {
            $this->transactions->save($id, $facts + [
                'invoice_id' => $invoice !== null ? (int) $invoice->id : 0,
                'client_id'  => $invoice !== null ? (int) $invoice->userid : 0,
                'state'      => Transactions::UNMATCHED,
            ]);
            $this->logger->alertStaff(
                'a payment has no invoice',
                sprintf(
                    'Payment %s of %.2f %s was received, but it could not be added to an invoice. Add it by hand.',
                    $id,
                    $amount,
                    $facts['currency']
                ),
                ['transaction' => $id, 'custom_data' => $transaction['custom_data'] ?? null]
            );

            return self::PAID;
        }

        $invoiceId = (int) $invoice->id;
        $clientId  = (int) $invoice->userid;
        $wasStatus = (string) $invoice->status;

        // Out of "open" before the payment is added: that runs InvoicePaid,
        // which cancels the open payments of this invoice.
        $this->transactions->save($id, $facts + [
            'invoice_id' => $invoiceId,
            'client_id'  => $clientId,
            'state'      => Transactions::CREDITING,
        ]);

        if (!$this->invoices->hasTransaction($id)
            && !$this->invoices->addPayment($invoiceId, $id, $amount, $facts['fee'])) {
            throw new \RuntimeException('WHMCS did not add payment ' . $id . ' to invoice ' . $invoiceId . '.');
        }

        $this->transactions->save($id, ['state' => Transactions::SETTLED, 'settled_at' => date('Y-m-d H:i:s')]);
        $this->customers->learnFrom($clientId, $transaction);
        $this->logger->transaction(['transaction' => $id, 'invoice' => $invoiceId] + $facts, 'Success');
        $this->afterCharge($subscriptionId, $row, $clientId, $transaction);

        if ($wasStatus !== 'Unpaid') {
            $this->logger->alertStaff(
                'payment for an invoice that was not open',
                sprintf(
                    'Payment %s of %.2f %s arrived for invoice %d, which was already "%s". Check whether to refund it.',
                    $id,
                    $amount,
                    $facts['currency'],
                    $invoiceId,
                    $wasStatus
                ),
                ['transaction' => $id, 'invoice' => $invoiceId],
                $clientId
            );
        } elseif ($expected !== null && abs($expected - $amount) >= 0.01) {
            $this->logger->activity(sprintf(
                'invoice %d: %.2f was asked and %.2f was paid (%s)',
                $invoiceId,
                $expected,
                $amount,
                $id
            ), $clientId);
        }

        return self::PAID;
    }

    /** The payment is safe on the invoice. A problem here must not undo that; the cron tries again. */
    private function afterCharge(string $subscriptionId, ?object $row, int $clientId, array $transaction): void
    {
        if ($subscriptionId === '') {
            return;
        }

        try {
            if ($row !== null && $row->kind === 'auto') {
                $this->subscriptions->begin($subscriptionId, $clientId, json_decode((string) $row->covers, true) ?: [], $transaction);
            } else {
                $this->subscriptions->rememberCard($subscriptionId, $transaction);
                $this->subscriptions->sync($subscriptionId);
            }
        } catch (\Throwable $e) {
            $this->logger->alertStaff(
                'an automatic payment was not set up completely',
                'Subscription ' . $subscriptionId . ' of payment ' . $transaction['id'] . ': ' . $e->getMessage(),
                ['subscription' => $subscriptionId],
                $clientId
            );
        }
    }

    /** Our own record decides. custom_data is only for payments of the old module. */
    private function invoiceOf(array $transaction, ?object $row): ?object
    {
        if ($row !== null && (int) $row->invoice_id > 0) {
            return $this->invoices->find((int) $row->invoice_id);
        }

        if (($transaction['origin'] ?? '') === 'subscription_recurring') {
            return $this->subscriptions->invoiceForCharge((string) $transaction['subscription_id']);
        }

        $data    = $transaction['custom_data'] ?? [];
        $invoice = $this->invoices->find((int) ($data['invoice_id'] ?? 0));
        $client  = (int) ($data['client_id'] ?? $data['whmcs_user_id'] ?? 0);

        return $invoice !== null && (int) $invoice->userid === $client ? $invoice : null;
    }

    /** The invoice was paid another way or cancelled, so nobody must be able to pay it in Paddle. */
    public function cancelOpen(int $invoiceId): void
    {
        foreach ($this->transactions->allOpenFor($invoiceId) as $row) {
            try {
                $this->api->call('PATCH', '/transactions/' . $row->transaction_id, ['status' => 'canceled']);
                $this->transactions->save($row->transaction_id, ['state' => Transactions::CANCELLED]);
            } catch (\Throwable $e) {
                // Paid at this very moment, or Paddle is not reachable. The cron asks again.
                $this->logger->activity('payment ' . $row->transaction_id . ' was not cancelled: ' . $e->getMessage());
            }
        }
    }
}
