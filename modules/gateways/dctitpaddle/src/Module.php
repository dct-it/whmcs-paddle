<?php

declare(strict_types=1);

namespace DCTIT\Paddle;

use DCTIT\Paddle\Api\HttpPaddleApi;
use DCTIT\Paddle\Api\PaddleApi;
use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Customer\CustomerService;
use DCTIT\Paddle\Customer\SavedCards;
use DCTIT\Paddle\Invoice\InvoiceService;
use DCTIT\Paddle\Payment\PaymentService;
use DCTIT\Paddle\Payment\Reconciler;
use DCTIT\Paddle\Payment\RefundService;
use DCTIT\Paddle\Storage\Adjustments;
use DCTIT\Paddle\Storage\Customers;
use DCTIT\Paddle\Storage\Events;
use DCTIT\Paddle\Storage\Subscriptions;
use DCTIT\Paddle\Storage\Transactions;
use DCTIT\Paddle\Subscription\Renewables;
use DCTIT\Paddle\Subscription\SubscriptionService;
use DCTIT\Paddle\Support\Logger;
use DCTIT\Paddle\Webhook\EventHandler;

/** Puts the parts together. Making it asks Paddle nothing. */
final class Module
{
    private static ?self $instance = null;

    public readonly Settings $settings;
    public readonly Logger $logger;
    public readonly PaddleApi $api;
    public readonly InvoiceService $invoices;
    public readonly Transactions $transactions;
    public readonly Events $events;
    public readonly CustomerService $customers;
    public readonly SavedCards $savedCards;
    public readonly SubscriptionService $subscriptions;
    public readonly PaymentService $payments;
    public readonly RefundService $refunds;
    public readonly EventHandler $eventHandler;
    public readonly Reconciler $reconciler;

    public function __construct(Settings $settings, ?PaddleApi $api = null)
    {
        $this->settings     = $settings;
        $this->logger       = new Logger($settings);
        $this->api          = $api ?? new HttpPaddleApi($settings, $this->logger);
        $this->invoices     = new InvoiceService($settings);
        $this->transactions = new Transactions($settings->environment());
        $this->events       = new Events();
        $this->customers    = new CustomerService($this->api, new Customers($settings->environment()), $this->logger);
        $this->savedCards   = new SavedCards($this->api, $settings, $this->customers, $this->logger);
        $this->subscriptions = new SubscriptionService(
            $this->api,
            $settings,
            $this->invoices,
            new Renewables(),
            new Subscriptions($settings->environment()),
            $this->transactions,
            $this->logger,
        );
        $this->payments     = new PaymentService(
            $this->api,
            $this->customers,
            $this->invoices,
            $this->transactions,
            $this->subscriptions,
            $this->logger,
        );
        $this->refunds      = new RefundService($this->api, $this->invoices, new Adjustments(), $this->logger);
        $this->eventHandler = new EventHandler(
            $this->events,
            $this->payments,
            $this->refunds,
            $this->subscriptions,
            $this->logger,
        );
        $this->reconciler   = new Reconciler(
            $this->payments,
            $this->transactions,
            $this->events,
            $this->eventHandler,
            $this->subscriptions,
            $this->logger,
        );
    }

    public static function boot(): self
    {
        return self::$instance ??= new self(Settings::load());
    }
}
