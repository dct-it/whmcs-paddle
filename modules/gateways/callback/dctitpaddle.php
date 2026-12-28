<?php

/**
 * Two callers:
 *   Paddle    webhooks, recognised by their signature header
 *   customer  the buttons of the invoice, with a session and a form token
 */

declare(strict_types=1);

use DCTIT\Paddle\Module;
use DCTIT\Paddle\Payment\PaymentException;
use DCTIT\Paddle\Payment\PaymentService;
use DCTIT\Paddle\Support\Lang;
use DCTIT\Paddle\Webhook\Signature;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../dctitpaddle/autoload.php';

$module = Module::boot();

if (!$module->settings->isActive()) {
    http_response_code(404);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

isset($_SERVER['HTTP_PADDLE_SIGNATURE'])
    ? dctitpaddle_webhook($module, (string) $_SERVER['HTTP_PADDLE_SIGNATURE'])
    : dctitpaddle_customer($module);

/** Save the message, answer Paddle, and only then do the work: Paddle waits for 5 seconds. */
function dctitpaddle_webhook(Module $module, string $signature): never
{
    $body = (string) file_get_contents('php://input');

    if (!Signature::isValid($signature, $body, $module->settings->webhookSecret())) {
        // The content is not logged: it can be from anybody.
        $module->logger->activity('a webhook with a wrong signature was refused');
        http_response_code(403);
        exit;
    }

    $event = json_decode($body, true);

    if (!is_array($event) || empty($event['event_id']) || empty($event['event_type'])) {
        http_response_code(400);
        exit;
    }

    // An error up to here gives a 500, and Paddle sends it again.
    $isNew = $module->events->add($event);

    dctitpaddle_answerNow();

    if ($isNew) {
        $module->eventHandler->handle((string) $event['event_id']);
    }

    exit;
}

function dctitpaddle_answerNow(): void
{
    ignore_user_abort(true);
    set_time_limit(120);
    http_response_code(200);

    foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
        if (function_exists($finish)) {
            $finish();

            return;
        }
    }

    header('Content-Length: 0');
    header('Connection: close');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    flush();
}

function dctitpaddle_customer(Module $module): never
{
    $invoiceId = (int) ($_POST['invoiceid'] ?? 0);
    $clientId  = (int) ((new WHMCS\Authentication\CurrentUser())->client()->id ?? 0);

    if (!$module->invoices->belongsTo($invoiceId, $clientId)) {
        dctitpaddle_json(['message' => Lang::get('session_expired')], 403);
    }

    match ((string) ($_POST['action'] ?? '')) {
        'pay'    => dctitpaddle_pay($module, $invoiceId),
        'status' => dctitpaddle_invoiceStatus($module, $invoiceId),
        default  => dctitpaddle_json([], 400),
    };
}

function dctitpaddle_pay(Module $module, int $invoiceId): never
{
    check_token();

    // Sent by a WHMCS page that only forwards to the payment. The invoice opens the window.
    if (empty($_POST['ajax'])) {
        header('Location: ' . $module->invoices->url($invoiceId, ['paddle' => 'pay']), true, 303);
        exit;
    }

    session_write_close();

    try {
        $id = $module->payments->start($invoiceId, ($_POST['mode'] ?? '') === 'auto');
        dctitpaddle_json([
            'transactionId'     => $id,
            'customerAuthToken' => $module->savedCards->token((int) $module->invoices->find($invoiceId)->userid),
        ]);
    } catch (PaymentException $e) {
        dctitpaddle_json($e->getMessage() === 'payment_in_progress'
            ? ['reload' => $module->invoices->url($invoiceId, ['paddle' => 'done'])]
            : ['message' => Lang::get($e->getMessage())]);
    } catch (Throwable $e) {
        $module->logger->transaction(['invoice' => $invoiceId, 'error' => $e->getMessage()], 'Could not start');
        dctitpaddle_json(['message' => Lang::get('try_again')]);
    }
}

/** Asked every few seconds after a payment. Paddle is asked only when the webhook takes long. */
function dctitpaddle_invoiceStatus(Module $module, int $invoiceId): never
{
    session_write_close();

    $open = $module->transactions->openFor($invoiceId);
    $seen = null;

    try {
        if ($open !== null && (time() - (int) strtotime((string) $open->checked_at)) > 8) {
            $seen = $module->payments->settle($open->transaction_id);
        }
    } catch (Throwable $e) {
        $module->logger->activity('asking for payment ' . $open->transaction_id . ' failed: ' . $e->getMessage());
    }

    $invoice = $module->invoices->find($invoiceId);
    dctitpaddle_json([
        'paid'   => $invoice !== null && $invoice->status !== 'Unpaid',
        // Paddle knows of no payment: somebody opened this page without paying.
        'unpaid' => $seen === PaymentService::NONE,
    ]);
}

function dctitpaddle_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
