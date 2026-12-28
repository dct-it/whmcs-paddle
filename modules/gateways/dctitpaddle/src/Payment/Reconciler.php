<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Payment;

use DCTIT\Paddle\Storage\Events;
use DCTIT\Paddle\Storage\Transactions;
use DCTIT\Paddle\Subscription\SubscriptionService;
use DCTIT\Paddle\Support\Logger;
use DCTIT\Paddle\Webhook\EventHandler;

/** Runs with the WHMCS cron. Finds what a lost or failed webhook left behind. */
final class Reconciler
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly Transactions $transactions,
        private readonly Events $events,
        private readonly EventHandler $handler,
        private readonly SubscriptionService $subscriptions,
        private readonly Logger $logger,
    ) {
    }

    /** @return array{events:int,checked:int,paid:int,errors:int} */
    public function run(int $limit = 25): array
    {
        $stats = ['events' => 0, 'checked' => 0, 'paid' => 0, 'errors' => 0];

        foreach ($this->events->waiting($limit) as $eventId) {
            $stats['events']++;
            $stats['errors'] += $this->handler->handle($eventId) ? 0 : 1;
        }

        foreach ($this->transactions->toCheck($limit) as $row) {
            $stats['checked']++;

            try {
                $stats['paid'] += $this->payments->settle($row->transaction_id) === PaymentService::PAID ? 1 : 0;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->transactions->save($row->transaction_id, ['checked_at' => date('Y-m-d H:i:s')]);
                $this->logger->activity('checking payment ' . $row->transaction_id . ' failed: ' . $e->getMessage());
            }
        }

        $stats['errors'] += $this->subscriptions->syncAll();
        $this->events->prune();

        return $stats;
    }
}
