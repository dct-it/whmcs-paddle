<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Subscription;

use DCTIT\Paddle\Api\ApiException;
use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Customer\SavedCards;
use DCTIT\Paddle\Invoice\InvoiceLine;
use DCTIT\Paddle\Invoice\InvoiceService;
use DCTIT\Paddle\Payment\ItemBuilder;
use DCTIT\Paddle\Storage\Subscriptions;
use DCTIT\Paddle\Storage\Transactions;
use DCTIT\Paddle\Support\Lock;
use DCTIT\Paddle\Support\Logger;
use WHMCS\Database\Capsule;

/**
 * Automatic payments.
 *
 * WHMCS decides what is due, how much and when. Paddle only charges it: before
 * each charge, sync() copies the amount and the date from the renewal invoice
 * into the Paddle subscription.
 */
final class SubscriptionService
{
    private const MAX_MONTHS = 36;
    /** Paddle allows no changes in the last 30 minutes before a charge. */
    private const TOO_CLOSE = 3600;

    /** @var callable(string,array):string Adds a payment to its invoice. */
    private $settle;

    public function __construct(
        private readonly PaddleApi $api,
        private readonly Settings $settings,
        private readonly InvoiceService $invoices,
        private readonly Renewables $renewables,
        private readonly Subscriptions $subscriptions,
        private readonly Transactions $transactions,
        private readonly Logger $logger,
    ) {
        $this->settle = static fn (): string => '';
    }

    public function settleWith(callable $settle): void
    {
        $this->settle = $settle;
    }

    // ------------------------------------------------------------- starting

    /**
     * What a subscription started with this invoice would cover: everything
     * recurring on it with the same period and the same next date. Empty when
     * automatic payment is not possible.
     *
     * @return array<string,Renewable>
     */
    public function plan(int $invoiceId): array
    {
        if (!$this->settings->autoPayEnabled()) {
            return [];
        }

        $found = [];

        foreach ($this->invoices->lines($invoiceId) as $line) {
            $one = $this->renewables->find($line->key);

            if ($one !== null && $one->stays && $one->months > 0 && $one->months <= self::MAX_MONTHS
                && $one->amount > 0 && !$this->isRunning($one->subscriptionId)) {
                $found[$one->key] = $one;
            }
        }

        if ($found === []) {
            return [];
        }

        // Paddle takes one period per subscription. The most expensive thing decides.
        uasort($found, static fn (Renewable $a, Renewable $b): int => $b->amount <=> $a->amount);
        $first = reset($found);

        return array_filter($found, static fn (Renewable $one): bool =>
            $one->months === $first->months && $one->nextDue === $first->nextDue);
    }

    /**
     * What the customer is told before choosing automatic payment.
     *
     * @return array{amount:float,cycle:array{interval:string,frequency:int},date:string}|null
     */
    public function offer(int $invoiceId): ?array
    {
        $covers  = $this->plan($invoiceId);
        $invoice = $covers === [] ? null : $this->invoices->find($invoiceId);

        if ($invoice === null) {
            return null;
        }

        $first = reset($covers);
        $sum   = round(array_sum(array_map(static fn (Renewable $one): float => $one->amount, $covers)), 2);
        $next  = new \DateTimeImmutable($first->nextDue);

        // WHMCS moves the due date when this invoice is paid.
        if ($first->nextDue <= $invoice->duedate) {
            $next = $next->modify('+' . $first->months . ' months');
        }

        return [
            'amount' => round($sum + $this->fee((int) $invoice->userid, $sum), 2),
            'cycle'  => Renewable::cycle($first->months),
            'date'   => $next->format('j F Y'),
        ];
    }

    /** Our own fee addon, when it is on. */
    private function fee(int $clientId, float $sum): float
    {
        return function_exists('dctitgatewayfees_amount')
            ? (float) dctitgatewayfees_amount($clientId, Settings::GATEWAY, $sum)
            : 0.0;
    }

    private function isRunning(string $subscriptionId): bool
    {
        if ($subscriptionId === '') {
            return false;
        }

        $row = $this->subscriptions->find($subscriptionId);

        // An ID of another gateway, for example an old PayPal subscription: hands off.
        return $row === null || $row->status !== 'canceled';
    }

    /** The first payment of a new subscription was made. */
    public function begin(string $subscriptionId, int $clientId, array $keys, array $transaction): void
    {
        $covered = array_filter(array_map($this->renewables->find(...), $keys));

        if ($covered === []) {
            throw new \RuntimeException('What it should pay for does not exist any more. Cancel it in Paddle.');
        }

        // Saved before Paddle is asked. If that fails, the cron still knows
        // this subscription and sets it up.
        $cycle = Renewable::cycle(reset($covered)->months);
        $this->subscriptions->save($subscriptionId, [
            'client_id'       => $clientId,
            'status'          => 'active',
            'cycle_interval'  => $cycle['interval'],
            'cycle_frequency' => $cycle['frequency'],
        ]);
        $this->renewables->link(array_map(static fn (Renewable $one): string => $one->key, $covered), $subscriptionId);
        $this->refresh($subscriptionId, $clientId);
        $this->rememberCard($subscriptionId, $transaction);
        $this->logger->activity('automatic payment started, subscription ' . $subscriptionId, $clientId);
        $this->sync($subscriptionId);
    }

    /** Read the subscription from Paddle and save it. */
    private function refresh(string $subscriptionId, ?int $clientId = null): object
    {
        $this->save($this->api->call('GET', '/subscriptions/' . $subscriptionId)['data'], $clientId);

        return $this->subscriptions->find($subscriptionId);
    }

    private function save(array $data, ?int $clientId = null, string $eventTime = ''): void
    {
        $values = [
            'status'          => (string) $data['status'],
            'cycle_interval'  => (string) ($data['billing_cycle']['interval'] ?? ''),
            'cycle_frequency' => (int) ($data['billing_cycle']['frequency'] ?? 0),
            'next_billed_at'  => empty($data['next_billed_at']) ? null : gmdate('Y-m-d H:i:s', strtotime($data['next_billed_at'])),
        ];

        $this->subscriptions->save((string) $data['id'], $values
            + ($clientId !== null ? ['client_id' => $clientId] : [])
            + ($eventTime !== '' ? ['updated_event_at' => $eventTime] : []));
    }

    public function rememberCard(string $subscriptionId, array $transaction): void
    {
        if (($card = self::cardOf($transaction)) !== '' && $this->subscriptions->find($subscriptionId) !== null) {
            $this->subscriptions->save($subscriptionId, ['card' => $card]);
        }
    }

    /** For example "Visa 4242" or "PayPal". */
    private static function cardOf(array $transaction): string
    {
        foreach ($transaction['payments'] ?? [] as $payment) {
            $method = $payment['method_details'] ?? [];

            if (!in_array($payment['status'] ?? '', ['captured', 'authorized'], true)) {
                continue;
            }

            if (!empty($method['card']['last4'])) {
                return SavedCards::brand((string) $method['card']['type']) . ' ' . $method['card']['last4'];
            }

            return SavedCards::brand((string) ($method['type'] ?? ''));
        }

        return '';
    }

    // ----------------------------------------------- keeping it up to date

    /**
     * Bring one subscription in line with WHMCS: drop what was cancelled, and
     * set amount and date of the next charge. Asks Paddle only if something is
     * different from the last time.
     */
    public function sync(string $subscriptionId): void
    {
        $sub = $this->subscriptions->find($subscriptionId);

        if ($sub === null || $sub->status === 'canceled') {
            return;
        }

        // The planned moment has passed, so Paddle has charged or is trying to.
        // First find out what happened: planning again now could charge twice.
        if (self::time($sub->prepared_for ?? $sub->next_billed_at) <= time() || $sub->status === 'past_due') {
            $isWaiting = $this->catchUp($sub);
            $sub       = $this->subscriptions->find($subscriptionId);

            if ($sub->status === 'canceled' || ($isWaiting && $sub->status !== 'past_due')) {
                return;
            }
        }

        Lock::run('sub_' . $subscriptionId, fn () => $this->align($this->subscriptions->find($subscriptionId)));
    }

    public function syncClient(int $clientId): void
    {
        foreach ($this->subscriptions->running($clientId) as $sub) {
            $this->sync($sub->subscription_id);
        }
    }

    /** @return int How many failed. */
    public function syncAll(): int
    {
        $failed = 0;

        foreach ($this->subscriptions->running() as $sub) {
            try {
                $this->sync($sub->subscription_id);
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->activity('subscription ' . $sub->subscription_id . ' was not updated: ' . $e->getMessage(), (int) $sub->client_id);
            }
        }

        return $failed;
    }

    /** True while the charge that was planned is not decided yet. */
    private function catchUp(object $sub): bool
    {
        $id      = (string) $sub->subscription_id;
        $planned = self::time($sub->prepared_for ?? $sub->next_billed_at);
        $waiting = false;
        $list    = $this->api->call(
            'GET',
            '/transactions?per_page=10&order_by=created_at[DESC]&subscription_id=' . $id
        )['data'];

        foreach (array_reverse($list) as $transaction) {
            // An older change of the card. Its own message was handled already.
            if (($transaction['origin'] ?? '') === 'subscription_payment_method_change') {
                continue;
            }

            $known = $this->transactions->find((string) $transaction['id']);

            if (($transaction['status'] ?? '') === 'completed' && ($known === null || $known->state === Transactions::OPEN)) {
                ($this->settle)((string) $transaction['id'], $transaction);
                $known = $this->transactions->find((string) $transaction['id']);
            }

            if (($transaction['origin'] ?? '') === 'subscription_recurring'
                && ($transaction['status'] ?? '') !== 'canceled'
                && (int) strtotime((string) ($transaction['created_at'] ?? '')) >= $planned - self::TOO_CLOSE
                && !in_array($known->state ?? '', [Transactions::SETTLED, Transactions::UNMATCHED], true)) {
                $waiting = true;
            }
        }

        $this->refresh($id);

        if (!$waiting) {
            $this->subscriptions->save($id, ['prepared_for' => null]);
        }

        return $waiting;
    }

    private function align(object $sub): void
    {
        $id     = (string) $sub->subscription_id;
        $linked = $this->renewables->of($id);
        $stay   = array_filter($linked, static fn (Renewable $one): bool => $one->stays);

        if ((bool) $sub->cancel_requested || $stay === []) {
            $this->cancel($id, 'nothing is left to renew');

            return;
        }

        if (count($stay) < count($linked)) {
            $this->renewables->unlinkAll($id);
            $this->renewables->link(array_keys($stay), $id);
        }

        $invoice = $this->openInvoice($id, array_keys($stay));

        if ($sub->status === 'past_due') {
            // Paid in another way in the meantime. Paddle would go on trying the
            // card, and it allows no other change now.
            if ($invoice === null) {
                $this->cancel($id, 'the overdue invoice was paid in another way');
            }

            return;
        }

        if ($sub->status !== 'active' || self::time($sub->next_billed_at) < time() + self::TOO_CLOSE) {
            return;
        }

        [$items, $amount] = $invoice !== null
            ? $this->itemsOfInvoice($sub, $invoice, $stay)
            : $this->itemsWithoutInvoice($sub, $stay);
        $date        = $this->chargeDate($sub, $invoice, $stay);
        $fingerprint = sha1((string) json_encode([$items, $date]));

        if ($sub->fingerprint === $fingerprint) {
            return;
        }

        // Paddle refuses both in one request. The date goes first: if the second
        // request fails, nothing is charged too early, and the cron tries again.
        // "do_not_bill" is about now: nothing is charged or credited for the change.
        if (abs($date - self::time($sub->next_billed_at)) > 60) {
            $this->api->call('PATCH', '/subscriptions/' . $id, [
                'next_billed_at'         => gmdate('Y-m-d\TH:i:s\Z', $date),
                'proration_billing_mode' => 'do_not_bill',
            ]);
        }

        $this->save($this->api->call('PATCH', '/subscriptions/' . $id, [
            'items'                  => $items,
            'proration_billing_mode' => 'do_not_bill',
        ])['data']);
        $this->subscriptions->save($id, [
            'fingerprint'         => $fingerprint,
            'amount'              => $amount,
            'prepared_invoice_id' => $invoice !== null ? (int) $invoice->id : 0,
            'prepared_for'        => gmdate('Y-m-d H:i:s', $date),
        ]);
    }

    /** The unpaid renewal invoice that this subscription has to pay. */
    private function openInvoice(string $subscriptionId, array $keys): ?object
    {
        $query = Capsule::table('tblinvoices')
            ->join('tblinvoiceitems', 'tblinvoiceitems.invoiceid', '=', 'tblinvoices.id')
            ->where('tblinvoices.status', 'Unpaid')
            ->where(static function ($any) use ($keys): void {
                $types = ['service' => ['Hosting'], 'addon' => ['Addon'], 'domain' => ['Domain', 'DomainRegister', 'DomainTransfer']];

                foreach ($keys as $key) {
                    [$kind, $relid] = explode('_', $key, 2);
                    $any->orWhere(static fn ($one) => $one
                        ->whereIn('tblinvoiceitems.type', $types[$kind])->where('tblinvoiceitems.relid', (int) $relid));
                }
            })
            ->orderBy('tblinvoices.duedate')->orderBy('tblinvoices.id')
            ->select('tblinvoices.*')->distinct();

        foreach ($query->get() as $invoice) {
            if (!$this->hasPaid($subscriptionId, (int) $invoice->id)) {
                return $invoice;
            }
        }

        return null;
    }

    /** A subscription pays an invoice once, also when the invoice needs more than that. */
    private function hasPaid(string $subscriptionId, int $invoiceId): bool
    {
        foreach ($this->transactions->forInvoice($invoiceId) as $row) {
            if ($row->subscription_id === $subscriptionId
                && in_array($row->state, [Transactions::SETTLED, Transactions::CREDITING], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lines of this subscription with their part of our fee, and a late fee if
     * it is the first one on the invoice. Other things on the invoice are not charged: the customer
     * didn't agree to pay those automatically.
     *
     * @param array<string,Renewable> $stay
     */
    private function itemsOfInvoice(object $sub, object $invoice, array $stay): array
    {
        $lines  = $this->invoices->lines((int) $invoice->id);
        $before = [];

        foreach ($lines as $line) {
            $other = $this->renewables->find($line->key)?->subscriptionId;
            $row   = $other && $other !== $sub->subscription_id ? $this->subscriptions->find($other) : null;

            if ($row !== null && (int) $row->id < (int) $sub->id) {
                $before[(int) $row->id][] = $line;
            }
        }

        $isFee = static fn (InvoiceLine $line): bool => $line->type === 'dctitgatewayfee';
        $mine  = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => !$isFee($line)
            && (isset($stay[$line->key]) || ($before === [] && $line->type === 'LateFee'))));
        $fee   = $this->feeShare(array_filter($lines, $isFee), $lines, $mine, $before, (int) $sub->client_id);

        if ($fee !== null) {
            $mine[] = $fee;
        }

        $sum    = round(array_sum(array_map(static fn (InvoiceLine $line): float => $line->amount, $mine)), 2);
        $amount = min($sum, $this->invoices->outstanding($invoice));

        if ($amount <= 0) {
            return $this->itemsWithoutInvoice($sub, $stay);
        }

        $cycle  = self::cycleOf($sub);
        $simple = $amount === $sum
            && array_filter($mine, static fn (InvoiceLine $line): bool => $line->amount < 0) === [];
        $items  = $simple
            ? array_map(static fn (InvoiceLine $line): array => ItemBuilder::item($line->name, $line->amount, (int) $invoice->id, $cycle), $mine)
            : [ItemBuilder::item(implode(', ', array_map(static fn (Renewable $one): string => $one->name, $stay)), $amount, (int) $invoice->id, $cycle)];

        return [$items, $amount];
    }

    /**
     * The part of the invoice's fee that belongs to these lines. Whoever pays the
     * last part takes what is left, so the invoice always ends at exactly zero.
     *
     * @param InvoiceLine[] $fees
     * @param InvoiceLine[] $lines
     * @param InvoiceLine[] $mine
     * @param array<int,InvoiceLine[]> $before What older subscriptions pay on this invoice.
     */
    private function feeShare(array $fees, array $lines, array $mine, array $before, int $clientId): ?InvoiceLine
    {
        $total = static fn (array $some): float => round(array_sum(array_map(static fn (InvoiceLine $line): float => $line->amount, $some)), 2);
        $left  = $total($fees);

        if ($fees === [] || $mine === []) {
            return null;
        }

        ksort($before);

        foreach ($before as $theirs) {
            $left = max(0.0, round($left - $this->fee($clientId, $total($theirs)), 2));
        }

        $covered = count($mine) + count($fees) + array_sum(array_map('count', $before));
        $share   = $covered >= count($lines) ? $left : min($left, $this->fee($clientId, $total($mine)));

        return $share > 0 ? new InvoiceLine(reset($fees)->key, reset($fees)->name, round($share, 2), 'dctitgatewayfee') : null;
    }

    /** Until the next renewal invoice exists: the normal prices. */
    private function itemsWithoutInvoice(object $sub, array $stay): array
    {
        $cycle = self::cycleOf($sub);
        $items = [];
        $sum   = 0.0;

        foreach ($stay as $one) {
            $items[] = ItemBuilder::item($one->name, $one->amount, 0, $cycle);
            $sum    += $one->amount;
        }

        $fee = $this->fee((int) $sub->client_id, $sum);

        if ($fee > 0) {
            $items[] = ItemBuilder::item('Gateway Fee', $fee, 0, $cycle);
        }

        return [$items, round($sum + $fee, 2)];
    }

    /** When to charge: in the morning (UTC) of the due date. */
    private function chargeDate(object $sub, ?object $invoice, array $stay): int
    {
        $current = self::time($sub->next_billed_at);
        $due     = $invoice !== null
            ? (string) $invoice->duedate
            : min(array_map(static fn (Renewable $one): string => $one->nextDue, $stay));
        $wanted  = (int) strtotime($due . ' 06:00:00 UTC');

        if ($invoice !== null) {
            if ($wanted >= time() + self::TOO_CLOSE) {
                return $wanted;
            }

            // Due already: charge soon, but don't push the moment away on every run.
            return $current < time() + 86400 ? $current : time() + 2 * self::TOO_CLOSE;
        }

        // WHMCS makes the invoice long before the due date. Without one, a
        // charge may not come near: there would be nothing to pay with it.
        $near = time() + 2 * 86400;

        if ($wanted >= $near) {
            return $wanted;
        }

        if ($current < $near) {
            $this->logger->alertStaff(
                'an automatic payment has no invoice',
                'Subscription ' . $sub->subscription_id . ' would charge the client soon, but WHMCS has no unpaid invoice for it. '
                    . 'The charge was moved by 5 days. Check why the renewal invoice is missing.',
                ['subscription' => $sub->subscription_id],
                (int) $sub->client_id
            );

            return $current + 5 * 86400;
        }

        return $current;
    }

    /** @return array{interval:string,frequency:int} */
    private static function cycleOf(object $sub): array
    {
        return ['interval' => (string) $sub->cycle_interval, 'frequency' => (int) $sub->cycle_frequency];
    }

    private static function time(?string $utc): int
    {
        return $utc === null ? PHP_INT_MAX : (int) strtotime($utc . ' UTC');
    }

    // --------------------------------------------------------------- paying

    /** The invoice for a charge that Paddle made by itself. */
    public function invoiceForCharge(string $subscriptionId): ?object
    {
        $sub = $this->subscriptions->find($subscriptionId);

        if ($sub === null) {
            return null;
        }

        $prepared = (int) $sub->prepared_invoice_id;

        if ($prepared > 0 && !$this->hasPaid($subscriptionId, $prepared)) {
            return $this->invoices->find($prepared);
        }

        $keys = array_keys($this->renewables->of($subscriptionId));

        return $keys === [] ? null : $this->openInvoice($subscriptionId, $keys);
    }

    /** The running subscription that will pay this invoice. */
    public function forInvoice(int $invoiceId): ?object
    {
        foreach ($this->invoices->lines($invoiceId) as $line) {
            $id  = $this->renewables->find($line->key)?->subscriptionId;
            $sub = $id ? $this->subscriptions->find($id) : null;

            if ($sub !== null && in_array($sub->status, ['active', 'past_due'], true) && !$this->hasPaid($id, $invoiceId)) {
                return $sub;
            }
        }

        return null;
    }

    /**
     * A payment that opens Paddle's window for the card of a subscription. When
     * a payment is overdue, it is that payment; otherwise it is for 0.00.
     */
    public function cardTransaction(string $subscriptionId): string
    {
        return (string) $this->api->call('GET', '/subscriptions/' . $subscriptionId . '/update-payment-method-transaction')['data']['id'];
    }

    // ----------------------------------------------------------- cancelling

    /** Called by WHMCS. True: WHMCS removes the ID from the service, so it is not covered any more. */
    public function cancelFromWhmcs(string $subscriptionId): bool
    {
        $linked = $this->renewables->of($subscriptionId);

        $stay   = array_filter($linked, static fn (Renewable $one): bool => $one->stays);

        // WHMCS also asks this for an upgrade. The service goes on, only with
        // another price, and sync() takes that from the next invoice.
        if (count($stay) === count($linked) && $this->renewables->isBeingUpgraded($linked)) {
            return false;
        }

        // WHMCS doesn't say which service it is about. If one is marked as
        // cancelled already, it is that one; otherwise it is one of the others.
        $others = count($stay) - (count($stay) < count($linked) ? 0 : 1);

        // The next sync() lowers the amount.
        if ($others > 0) {
            return true;
        }

        return $this->cancel($subscriptionId, 'cancelled in WHMCS');
    }

    /** Stops all further charges now. The service itself is not touched. */
    public function cancel(string $subscriptionId, string $why): bool
    {
        $sub    = $this->subscriptions->find($subscriptionId);
        $client = (int) ($sub->client_id ?? 0);

        try {
            $this->api->call('POST', '/subscriptions/' . $subscriptionId . '/cancel', ['effective_from' => 'immediately']);
        } catch (\Throwable $e) {
            if (!$this->isCanceledInPaddle($subscriptionId)) {
                $isNew = $sub !== null && !$sub->cancel_requested;

                if ($sub !== null) {
                    $this->subscriptions->save($subscriptionId, ['cancel_requested' => true]);
                }

                $text = 'Subscription ' . $subscriptionId . ' could not be cancelled in Paddle: ' . $e->getMessage()
                    . ' The WHMCS cron tries again. If it does not work before the next charge, cancel it in Paddle by hand.';
                $isNew
                    ? $this->logger->alertStaff('an automatic payment was not stopped', $text, ['subscription' => $subscriptionId], $client)
                    : $this->logger->activity($text, $client);

                return false;
            }
        }

        $this->ended($subscriptionId, $why, $client);

        return true;
    }

    private function isCanceledInPaddle(string $subscriptionId): bool
    {
        try {
            return $this->api->call('GET', '/subscriptions/' . $subscriptionId)['data']['status'] === 'canceled';
        } catch (ApiException $e) {
            return $e->status === 404;
        } catch (\Throwable) {
            return false;
        }
    }

    private function ended(string $subscriptionId, string $why, int $clientId): void
    {
        $this->renewables->unlinkAll($subscriptionId);

        if ($this->subscriptions->find($subscriptionId) !== null) {
            $this->subscriptions->save($subscriptionId, [
                'status' => 'canceled', 'cancel_requested' => false, 'next_billed_at' => null,
            ]);
        }

        $this->logger->activity('automatic payment ended, subscription ' . $subscriptionId . ': ' . $why, $clientId);
    }

    /** From the webhooks subscription.*. */
    public function handle(array $data, string $occurredAt): void
    {
        $id  = (string) $data['id'];
        $sub = $this->subscriptions->find($id);

        // Usually its first payment starts it here. This is for the case that the
        // message about that payment didn't have the subscription in it.
        if ($sub === null && $data['status'] !== 'canceled') {
            $first = $this->transactions->find((string) ($data['transaction_id'] ?? ''));

            if ($first !== null && $first->kind === 'auto' && $first->state === Transactions::SETTLED) {
                $this->transactions->save($first->transaction_id, ['subscription_id' => $id]);
                $this->begin($id, (int) $first->client_id, json_decode((string) $first->covers, true) ?: [], []);
            }

            return;
        }

        // Older than what we have: messages can arrive in the wrong order.
        if ($sub === null || $sub->status === 'canceled' || strcmp($occurredAt, (string) $sub->updated_event_at) < 0) {
            return;
        }

        if ($data['status'] === 'canceled') {
            $this->ended($id, 'cancelled in Paddle, by the customer or after failed payments', (int) $sub->client_id);

            return;
        }

        $this->save($data, null, $occurredAt);
    }

    // ----------------------------------------------------- for the customer

    public function ownedBy(string $subscriptionId, int $clientId): ?object
    {
        $sub = $this->subscriptions->find($subscriptionId);

        return $sub !== null && $clientId > 0 && (int) $sub->client_id === $clientId && $sub->status !== 'canceled' ? $sub : null;
    }

    public function has(int $clientId): bool
    {
        return $this->subscriptions->running($clientId) !== [];
    }

    /** @return array[] */
    public function listFor(int $clientId): array
    {
        return array_map(fn (object $sub): array => [
            'id'      => $sub->subscription_id,
            'covers'  => array_map(static fn (Renewable $one): string => $one->name, array_values($this->renewables->of($sub->subscription_id))),
            'amount'  => number_format((float) $sub->amount, 2) . ' ' . Settings::CURRENCY,
            'next'    => $sub->next_billed_at === null ? '' : gmdate('j F Y', self::time($sub->next_billed_at)),
            'card'    => (string) $sub->card,
            'overdue' => $sub->status === 'past_due',
        ], $this->subscriptions->running($clientId));
    }
}
