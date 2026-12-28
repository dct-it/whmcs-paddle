<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Invoice;

use DCTIT\Paddle\Module;
use DCTIT\Paddle\Support\Lang;

/**
 * What the customer sees on an unpaid invoice. It is plain HTML with its own
 * script, so it works in every theme.
 */
final class PayButton
{
    public function __construct(private readonly Module $module)
    {
    }

    public function html(int $invoiceId, string $label = ''): string
    {
        $settings = $this->module->settings;
        $done     = $this->isWaiting($invoiceId);
        $label    = $label !== '' ? $label : Lang::get('pay_now');
        [$buttons, $text] = $done ? [[], ''] : $this->choices($invoiceId, $label);

        $data = [
            'invoice'  => $invoiceId,
            'action'   => $settings->callbackUrl(),
            'token'    => $settings->clientToken(),
            'sandbox'  => $settings->isSandbox(),
            'waiting'  => $done,
            // With two ways to pay, the customer has to choose first.
            'start'    => ($_GET['paddle'] ?? '') === 'pay' && count($buttons) === 1,
            'doneUrl'  => $this->module->invoices->url($invoiceId, ['paddle' => 'done']),
            'viewUrl'  => $this->module->invoices->url($invoiceId),
            'messages' => [
                'failed' => Lang::get('try_again'),
                'slow'   => Lang::get('confirmation_slow'),
            ],
        ];

        $body = $done
            ? '<p>' . Lang::html('confirming') . '</p>'
            : $this->form($invoiceId, $settings->callbackUrl(), $buttons)
                . ($text !== '' ? '<p class="small">' . htmlspecialchars($text, ENT_QUOTES) . '</p>' : '');

        return '<div class="dctitpaddle" data-dctitpaddle="'
            . htmlspecialchars((string) json_encode($data, JSON_UNESCAPED_SLASHES), ENT_QUOTES) . '">'
            . $body
            . '<p class="dctitpaddle-message text-danger" role="alert" hidden></p></div>'
            . $this->scripts($settings->systemUrl());
    }

    /** The customer has just paid, so show no button that invites to pay again. */
    private function isWaiting(int $invoiceId): bool
    {
        if ($this->module->transactions->isBeingAdded($invoiceId)) {
            return true;
        }

        // The invoice can become paid while WHMCS is building this page.
        return ($_GET['paddle'] ?? '') === 'done'
            && ($this->module->transactions->openFor($invoiceId) !== null
                || ($this->module->invoices->find($invoiceId)->status ?? 'Unpaid') !== 'Unpaid');
    }

    /** @return array{0:array<string,string>,1:string} The buttons, and the text below them. */
    private function choices(int $invoiceId, string $label): array
    {
        $subscriptions = $this->module->subscriptions;
        $running       = $subscriptions->forInvoice($invoiceId);

        if ($running !== null) {
            return [['once' => $label], match (true) {
                $running->status === 'past_due'                     => Lang::get('auto_failed'),
                (int) $running->prepared_invoice_id === $invoiceId  => Lang::get(
                    'auto_will_pay',
                    gmdate('j F Y', (int) strtotime($running->next_billed_at . ' UTC'))
                ),
                default                                             => Lang::get('auto_will_pay_soon'),
            }];
        }

        $offer = $subscriptions->offer($invoiceId);

        if ($offer === null) {
            return [['once' => $label], ''];
        }

        ['interval' => $interval, 'frequency' => $count] = $offer['cycle'];

        return [
            ['once' => Lang::get('pay_once'), 'auto' => Lang::get('pay_auto')],
            Lang::get(
                'auto_explain',
                '$' . number_format($offer['amount'], 2),
                $count > 1 ? Lang::get('every_' . $interval . 's', $count) : Lang::get('every_' . $interval),
                $offer['date']
            ),
        ];
    }

    /** @param array<string,string> $buttons */
    private function form(int $invoiceId, string $action, array $buttons): string
    {
        $token = function_exists('generate_token') ? generate_token('form') : '';

        return '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES) . '">' . $token
            . '<input type="hidden" name="action" value="pay">'
            . '<input type="hidden" name="invoiceid" value="' . $invoiceId . '">'
            . implode(' ', array_map(
                static fn (string $mode, string $text): string => '<button type="submit" name="mode" value="' . $mode
                    . '" class="btn btn-primary">' . htmlspecialchars($text, ENT_QUOTES) . '</button>',
                array_keys($buttons),
                $buttons
            )) . '</form>';
    }

    /** Only on the invoice itself. Other WHMCS pages submit the form and end up there. */
    private function scripts(string $systemUrl): string
    {
        if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'viewinvoice.php') {
            return '';
        }

        return self::scriptTags($systemUrl);
    }

    public static function scriptTags(string $systemUrl, string $file = 'checkout.js'): string
    {
        $path    = 'modules/gateways/dctitpaddle/assets/' . $file;
        $version = (string) @filemtime(ROOTDIR . '/' . $path);

        // Paddle requires its script to come from its own address, always the latest.
        return '<script src="https://cdn.paddle.com/paddle/v2/paddle.js"></script>'
            . '<script src="' . htmlspecialchars($systemUrl . $path . '?v=' . $version, ENT_QUOTES) . '"></script>';
    }
}
