<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Webhook;

use DCTIT\Paddle\Payment\PaymentService;
use DCTIT\Paddle\Payment\RefundService;
use DCTIT\Paddle\Storage\Events;
use DCTIT\Paddle\Subscription\SubscriptionService;
use DCTIT\Paddle\Support\Lock;
use DCTIT\Paddle\Support\Logger;

/** Handles saved webhooks. Paddle can send one twice, late, or in another order. */
final class EventHandler
{
    public function __construct(
        private readonly Events $events,
        private readonly PaymentService $payments,
        private readonly RefundService $refunds,
        private readonly SubscriptionService $subscriptions,
        private readonly Logger $logger,
    ) {
    }

    /** False when it failed; the cron tries again. */
    public function handle(string $eventId): bool
    {
        try {
            return Lock::run('event_' . $eventId, function () use ($eventId): bool {
                $event = $this->events->find($eventId);

                if ($event !== null && $event->done_at === null) {
                    $this->dispatch((string) $event->event_type, json_decode($event->payload, true), $event);
                    $this->events->done($eventId);
                }

                return true;
            });
        } catch (\Throwable $e) {
            $this->events->failed($eventId, $e->getMessage());
            $event = $this->events->find($eventId);

            if ($event !== null && (int) $event->attempts >= Events::MAX_ATTEMPTS) {
                $this->logger->alertStaff(
                    'a message from Paddle could not be handled',
                    $event->event_type . ' (' . $eventId . '): ' . $e->getMessage()
                );
            }

            return false;
        }
    }

    private function dispatch(string $type, array $data, object $event): void
    {
        match (true) {
            $type === 'transaction.completed' => $this->payments->settle((string) $data['id'], $data),
            str_starts_with($type, 'adjustment.') => $this->refunds->handle($data),
            str_starts_with($type, 'subscription.') => $this->subscriptions->handle($data, (string) $event->occurred_at),
            default                           => null,
        };
    }
}
