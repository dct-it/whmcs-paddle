<?php

/**
 * All hooks of the Paddle module. WHMCS loads this file by itself while the
 * gateway is active, so nothing belongs in includes/hooks.
 */

declare(strict_types=1);

use DCTIT\Paddle\Module;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/autoload.php';

if (!function_exists('dctitpaddle_safely')) {
    /** A problem in here must never stop an invoice, an order or the cron. */
    function dctitpaddle_safely(string $what, callable $work): mixed
    {
        try {
            $module = Module::boot();

            return $module->settings->isActive() ? $work($module) : null;
        } catch (Throwable $e) {
            logActivity('Paddle: ' . $what . ' failed: ' . $e->getMessage());

            return null;
        }
    }
}

// Paid in another way or cancelled: its open Paddle payment must not be paid as well.
foreach (['InvoicePaid', 'InvoiceCancelled'] as $dctitpaddleHook) {
    add_hook($dctitpaddleHook, 1, static function (array $vars): void {
        dctitpaddle_safely('closing the open payment', static function (Module $module) use ($vars): void {
            $module->payments->cancelOpen((int) $vars['invoiceid']);
        });
    });
}

add_hook('AfterCronJob', 1, static function (): void {
    dctitpaddle_safely('the check for missed payments', static function (Module $module): void {
        $module->reconciler->run();
    });
});

// Anything that changes what is renewed, or for how much. Paddle is asked only
// if the next charge is really different; the cron does the same for all.
foreach (['InvoiceCreated', 'InvoicePaid', 'InvoiceCancelled'] as $dctitpaddleHook) {
    add_hook($dctitpaddleHook, 20, static function (array $vars): void {
        dctitpaddle_safely('updating automatic payments', static function (Module $module) use ($vars): void {
            $invoice = $module->invoices->find((int) $vars['invoiceid']);

            if ($invoice !== null) {
                $module->subscriptions->syncClient((int) $invoice->userid);
            }
        });
    });
}

add_hook('CancellationRequest', 20, static function (array $vars): void {
    dctitpaddle_safely('updating automatic payments', static function (Module $module) use ($vars): void {
        $module->subscriptions->syncClient((int) $vars['userid']);
    });
});

// A terminated service must not be charged again. WHMCS doesn't cancel the
// subscription by itself in this case.
add_hook('AfterModuleTerminate', 20, static function (array $vars): void {
    dctitpaddle_safely('updating automatic payments', static function (Module $module) use ($vars): void {
        $module->subscriptions->syncClient((int) ($vars['params']['userid'] ?? 0));
    });
});

// Deleted things have no subscription ID left, so look at all of them.
foreach (['ServiceDelete', 'DomainDelete', 'AddonDeleted', 'ClientClose', 'ClientDelete'] as $dctitpaddleHook) {
    add_hook($dctitpaddleHook, 20, static function (): void {
        dctitpaddle_safely('updating automatic payments', static function (Module $module): void {
            $module->subscriptions->syncAll();
        });
    });
}

// Data only, for the Payment Methods page: a theme that doesn't use
// {$dctitpaddleCards} looks the same as before. Deleting posts to autopay.php.
add_hook('ClientAreaPaymentMethods', 1, static function (): array {
    return ['dctitpaddleCards' => dctitpaddle_safely('reading the saved cards', static fn (Module $module): array =>
        $module->savedCards->listFor((int) ((new WHMCS\Authentication\CurrentUser())->client()->id ?? 0))) ?? []];
});

// Billing > Automatic payments, for clients who have any or may have a saved card.
add_hook('ClientAreaPrimaryNavbar', 1, static function ($navbar): void {
    dctitpaddle_safely('the menu', static function (Module $module) use ($navbar): void {
        $clientId = (int) ((new WHMCS\Authentication\CurrentUser())->client()->id ?? 0);
        $billing  = $clientId > 0 ? $navbar->getChild('Billing') : null;

        if ($billing !== null && ($module->subscriptions->has($clientId) || $module->savedCards->mayHave($clientId))) {
            $billing->addChild('dctitpaddle-autopay', [
                'label' => DCTIT\Paddle\Support\Lang::get('autopay_title'),
                'uri'   => $module->settings->pageUrl(),
                'order' => 25,
            ]);
        }
    });
});
