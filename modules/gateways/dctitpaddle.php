<?php

/**
 * Paddle Billing for WHMCS. Only the functions that WHMCS calls are here;
 * the work is done in dctitpaddle/src.
 */

declare(strict_types=1);

use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Invoice\PayButton;
use DCTIT\Paddle\Module;
use DCTIT\Paddle\Storage\Migrator;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/dctitpaddle/autoload.php';

function dctitpaddle_MetaData(): array
{
    return [
        'DisplayName'                 => 'DCT IT Paddle',
        'APIVersion'                  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage'            => false,
    ];
}

function dctitpaddle_config(): array
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'Paddle Billing',
        ],
        'environment' => [
            'FriendlyName' => 'Environment',
            'Type'         => 'dropdown',
            'Options'      => ['sandbox' => 'Sandbox', 'production' => 'Production'],
            'Default'      => 'sandbox',
            'Description'  => 'The keys below must be of the same environment.' . dctitpaddle_status(),
        ],
        'api_key' => [
            'FriendlyName' => 'API Key',
            'Type'         => 'password',
            'Size'         => '100',
            'Description'  => 'Paddle &rsaquo; Developer tools &rsaquo; Authentication.',
        ],
        'client_side_token' => [
            'FriendlyName' => 'Client-side Token',
            'Type'         => 'text',
            'Size'         => '60',
            'Description'  => 'For the payment window. This one is public.',
        ],
        'webhook_secret' => [
            'FriendlyName' => 'Webhook Secret',
            'Type'         => 'password',
            'Size'         => '100',
            'Description'  => 'The secret key of the notification destination in Paddle.',
        ],
        'auto_pay' => [
            'FriendlyName' => 'Automatic Payments',
            'Type'         => 'yesno',
            'Description'  => 'Customers can choose to renew automatically with a Paddle subscription.',
        ],
        'saved_cards' => [
            'FriendlyName' => 'Saved Cards',
            'Type'         => 'yesno',
            'Description'  => 'Offer saved cards. Also turn on "Saved payment methods" in Paddle &rsaquo; Checkout settings.',
        ],
        'debug_logging' => [
            'FriendlyName' => 'Debug Logging',
            'Type'         => 'yesno',
            'Description'  => 'Write every call to Paddle to the Module Log, with customer details. Leave it off on live.',
        ],
    ];
}

/** Makes the tables when needed, and shows the addresses to enter in Paddle. */
function dctitpaddle_status(): string
{
    try {
        if (!Migrator::installed()) {
            Migrator::migrate();
        }

        $settings = Settings::load();

        return '<br><br>Webhook address: <code>' . htmlspecialchars($settings->callbackUrl()) . '</code>'
            . '<br>Default payment link: <code>' . htmlspecialchars($settings->pageUrl()) . '</code>';
    } catch (Throwable $e) {
        return '<br><br><strong style="color:#a94442">Setup failed: ' . htmlspecialchars($e->getMessage()) . '</strong>';
    }
}

/** The payment button on the invoice. Asks Paddle nothing until it is clicked. */
function dctitpaddle_link(array $params): string
{
    try {
        return (new PayButton(Module::boot()))->html(
            (int) $params['invoiceid'],
            (string) ($params['langpaynow'] ?? '')
        );
    } catch (Throwable $e) {
        logActivity('Paddle: the payment button failed: ' . $e->getMessage());

        return '';
    }
}

/** WHMCS gives the amount without VAT; Paddle returns the VAT of that part too. */
function dctitpaddle_refund(array $params): array
{
    return Module::boot()->refunds->refund(
        (string) ($params['transid'] ?? ''),
        (float) ($params['amount'] ?? 0),
        (int) ($params['invoiceid'] ?? 0)
    );
}

/** WHMCS calls this for a cancellation request, a cancelled order, an upgrade and the staff button. */
function dctitpaddle_cancelSubscription(array $params): array
{
    $id = (string) ($params['subscriptionID'] ?? '');

    try {
        $done = Module::boot()->subscriptions->cancelFromWhmcs($id);
    } catch (Throwable $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    }

    return $done
        ? ['status' => 'success', 'rawdata' => 'Subscription ' . $id . ' is cancelled for this service.']
        : ['status' => 'error', 'rawdata' => 'Subscription ' . $id . ' stays for now. The Activity Log has the reason, if it is not an upgrade.'];
}

/** For staff, above the invoice. */
function dctitpaddle_adminstatusmsg(array $params): ?array
{
    try {
        $module = Module::boot();
        $rows   = $module->transactions->forInvoice((int) ($params['invoiceid'] ?? 0));
    } catch (Throwable) {
        return null;
    }

    if ($rows === []) {
        return null;
    }

    $row  = $rows[0];
    $link = $module->settings->dashboardUrl('transactions-v2/' . rawurlencode($row->transaction_id));
    $text = '<a href="' . htmlspecialchars($link) . '" target="_blank" rel="noopener">'
        . htmlspecialchars($row->transaction_id) . '</a>: ' . htmlspecialchars($row->state);

    if ($row->charged !== null) {
        $text .= sprintf(
            '. The customer paid %s %s, of which %s is VAT that Paddle collects.',
            htmlspecialchars((string) $row->charged),
            htmlspecialchars((string) $row->currency),
            htmlspecialchars((string) $row->tax)
        );
    }

    return ['type' => $row->state === 'settled' ? 'success' : 'info', 'title' => 'Paddle', 'message' => $text];
}
