<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Payment;

use DCTIT\Paddle\Api\ApiException;
use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Invoice\InvoiceService;
use DCTIT\Paddle\Storage\Adjustments;
use DCTIT\Paddle\Support\Lock;
use DCTIT\Paddle\Support\Logger;

/**
 * Refunds from WHMCS, and everything Paddle tells about refunds and chargebacks.
 *
 * Amounts in WHMCS are without VAT. Paddle adds the VAT of the refunded part
 * and gives it back to the customer too.
 */
final class RefundService
{
    /** These have taken money back already, or are about to. */
    private const TAKEN = ['approved', 'pending_approval'];

    public function __construct(
        private readonly PaddleApi $api,
        private readonly InvoiceService $invoices,
        private readonly Adjustments $adjustments,
        private readonly Logger $logger,
    ) {
    }

    /** @return array The answer that WHMCS wants from _refund. */
    public function refund(string $transactionId, float $amount, int $invoiceId, string $reason = ''): array
    {
        if (!str_starts_with($transactionId, 'txn_')) {
            return $this->declined('"' . $transactionId . '" is not a Paddle payment.');
        }

        try {
            // Paddle's webhook about this refund waits until it is saved here.
            return Lock::run('refund_' . $transactionId, fn (): array =>
                $this->send($transactionId, round($amount, 2), $invoiceId, $reason), 30);
        } catch (ApiException $e) {
            return $this->declined($e->getMessage());
        } catch (\Throwable $e) {
            // It may have worked. Say so, instead of inviting a second refund.
            return [
                'status'  => 'error',
                'rawdata' => 'No clear answer from Paddle: ' . $e->getMessage()
                    . ' Look in Paddle whether the refund exists before you try again.',
            ];
        }
    }

    private function send(string $transactionId, float $amount, int $invoiceId, string $reason): array
    {
        $payment = $this->api->call('GET', '/transactions/' . $transactionId . '?include=adjustments')['data'];

        if (($payment['status'] ?? '') !== 'completed') {
            return $this->declined('This payment is "' . ($payment['status'] ?? '') . '" in Paddle. Only a completed one can be refunded.');
        }

        $earlier = array_filter(
            $payment['adjustments'] ?? [],
            static fn (array $one): bool => in_array($one['status'] ?? '', self::TAKEN, true)
        );

        foreach ($earlier as $one) {
            if ($one['status'] === 'pending_approval') {
                return $this->declined('An earlier refund of this payment still waits for approval by Paddle. Try again after that.');
            }
        }

        $left  = $this->leftByItem($payment, $earlier);
        $total = array_sum($left);
        $cents = (int) ItemBuilder::cents($amount);

        if ($cents <= 0 || $cents > $total) {
            return $this->declined(sprintf(
                'Up to %.2f %s of this payment can still be refunded.',
                $total / 100,
                Settings::CURRENCY
            ));
        }

        $body = [
            'action'         => 'refund',
            'transaction_id' => $transactionId,
            'reason'         => $reason !== '' ? $reason : 'Refund of WHMCS invoice ' . $invoiceId,
        ];

        $body += $cents === $total && $earlier === []
            ? ['type' => 'full']
            : ['type' => 'partial', 'tax_mode' => 'external', 'items' => self::spread($left, $cents)];

        $made = $this->api->call('POST', '/adjustments', $body)['data'];
        $this->record($made, $invoiceId, true);
        $this->logger->transaction([
            'refund'      => $made['id'],
            'transaction' => $transactionId,
            'invoice'     => $invoiceId,
            'status'      => $made['status'],
            'without_vat' => ItemBuilder::money($made['totals']['subtotal'] ?? 0),
            'to_customer' => ItemBuilder::money($made['totals']['total'] ?? 0),
        ], 'Refund sent');

        return [
            'status'  => 'success',
            'transid' => (string) $made['id'],
            // Paddle gives back a part of its fee. WHMCS writes that as a negative fee.
            'fees'    => -ItemBuilder::money((int) ($made['totals']['fee'] ?? 0) - (int) ($made['totals']['retained_fee'] ?? 0)),
            'rawdata' => 'Paddle: ' . $made['status'] . ', refund ' . $made['id'],
        ];
    }

    /**
     * What can still be refunded of each item, in cents without VAT.
     *
     * @return array<string,int>
     */
    private function leftByItem(array $payment, array $earlier): array
    {
        $left = [];

        foreach ($payment['details']['line_items'] ?? [] as $item) {
            $left[(string) $item['id']] = (int) ($item['totals']['subtotal'] ?? 0) - (int) ($item['totals']['discount'] ?? 0);
        }

        foreach ($earlier as $adjustment) {
            $sign = str_ends_with((string) $adjustment['action'], '_reverse') ? 1 : -1;

            foreach ($adjustment['items'] ?? [] as $item) {
                if (isset($left[$item['item_id'] ?? ''])) {
                    $left[$item['item_id']] += $sign * (int) ($item['totals']['subtotal'] ?? 0);
                }
            }
        }

        return array_map(static fn (int $cents): int => max(0, $cents), $left);
    }

    /** @param array<string,int> $left */
    private static function spread(array $left, int $cents): array
    {
        $items = [];

        foreach ($left as $id => $available) {
            $part   = min($available, $cents);
            $cents -= $part;

            if ($part > 0) {
                $items[] = ['item_id' => $id, 'type' => 'partial', 'amount' => (string) $part];
            }
        }

        return $items;
    }

    /** From the webhooks adjustment.created and adjustment.updated. */
    public function handle(array $adjustment): void
    {
        Lock::run('refund_' . $adjustment['transaction_id'], function () use ($adjustment): void {
            $known  = $this->adjustments->find((string) $adjustment['id']);
            $status = (string) $adjustment['status'];

            // Messages can arrive in the wrong order: a decision stays a decision.
            if ($known !== null && ($known->status === $status || $status === 'pending_approval')) {
                return;
            }

            $invoiceId = $known !== null ? (int) $known->invoice_id : $this->invoices->ofTransaction((string) $adjustment['transaction_id']);
            $this->tell($adjustment, $known, $invoiceId);
            $this->record($adjustment, $invoiceId, $known !== null && (bool) $known->from_whmcs);
        }, 40);
    }

    private function tell(array $adjustment, ?object $known, int $invoiceId): void
    {
        $id     = (string) $adjustment['id'];
        $from   = (string) $adjustment['transaction_id'];
        $amount = ItemBuilder::money($adjustment['totals']['subtotal'] ?? 0);
        $about  = sprintf('Invoice %d, payment %s, %.2f %s without VAT (%s).', $invoiceId, $from, $amount, $adjustment['currency_code'] ?? Settings::CURRENCY, $id);
        $data   = ['invoice' => $invoiceId, 'transaction' => $from, 'adjustment' => $id];

        if ($adjustment['status'] === 'rejected') {
            $this->logger->alertStaff(
                'a refund was rejected',
                $about . ' Paddle did not give the money back.'
                    . ($known !== null && $known->from_whmcs ? ' WHMCS shows this refund as done, so correct the invoice.' : ''),
                $data
            );

            return;
        }

        if ($known !== null) {
            return;
        }

        switch ($adjustment['action']) {
            case 'refund':
                $this->logger->alertStaff(
                    'a refund was made in Paddle',
                    $about . ' It was not made from WHMCS, so add it to the invoice by hand.',
                    $data
                );
                break;
            case 'chargeback':
                $booked = $this->reverse($id, $from, $invoiceId);
                $this->logger->alertStaff(
                    'a customer took a payment back (chargeback)',
                    $about . ($booked
                        ? ' WHMCS has marked the payment as reversed. Decide about the service.'
                        : ' WHMCS could not mark the payment as reversed, so do it by hand. Decide about the service.'),
                    $data
                );
                break;
            case 'chargeback_warning':
                $this->logger->alertStaff('a chargeback is coming', $about . ' The bank of the customer has asked questions about this payment.', $data);
                break;
            case 'chargeback_reverse':
                $this->logger->alertStaff('a chargeback was won', $about . ' The money is back, so add the payment to the invoice again.', $data);
                break;
        }
    }

    /** What happens to the invoice then is set in WHMCS: Automation Settings, payment reversals. */
    private function reverse(string $adjustmentId, string $transactionId, int $invoiceId): bool
    {
        try {
            if (!function_exists('paymentReversed')) {
                require_once ROOTDIR . '/includes/invoicefunctions.php';
            }

            paymentReversed($adjustmentId, $transactionId, $invoiceId, Settings::GATEWAY);

            return true;
        } catch (\Throwable $e) {
            $this->logger->activity('payment ' . $transactionId . ' was not reversed: ' . $e->getMessage());

            return false;
        }
    }

    private function record(array $adjustment, int $invoiceId, bool $fromWhmcs): void
    {
        $this->adjustments->save((string) $adjustment['id'], [
            'transaction_id' => (string) $adjustment['transaction_id'],
            'invoice_id'     => $invoiceId,
            'action'         => (string) $adjustment['action'],
            'status'         => (string) $adjustment['status'],
            'amount'         => ItemBuilder::money($adjustment['totals']['subtotal'] ?? 0),
            'tax'            => ItemBuilder::money($adjustment['totals']['tax'] ?? 0),
            'from_whmcs'     => $fromWhmcs,
        ]);
    }

    private function declined(string $reason): array
    {
        $this->logger->transaction(['message' => $reason], 'Refund declined');

        return ['status' => 'declined', 'declinereason' => $reason, 'rawdata' => $reason];
    }
}
