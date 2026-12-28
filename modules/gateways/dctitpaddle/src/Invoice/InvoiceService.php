<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Invoice;

use DCTIT\Paddle\Config\Settings;
use WHMCS\Database\Capsule;

final class InvoiceService
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function find(int $invoiceId): ?object
    {
        return Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
    }

    public function belongsTo(int $invoiceId, int $clientId): bool
    {
        return $invoiceId > 0 && $clientId > 0
            && Capsule::table('tblinvoices')->where('id', $invoiceId)->where('userid', $clientId)->exists();
    }

    /** What is still to be paid. */
    public function outstanding(object $invoice): float
    {
        $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoice->id)
            ->sum(Capsule::raw('amountin - amountout'));

        return round((float) $invoice->total - $paid, 2);
    }

    public function currency(object $invoice): string
    {
        return strtoupper((string) Capsule::table('tblclients')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblclients.id', $invoice->userid)->value('tblcurrencies.code'));
    }

    /**
     * What the invoice is for, one line for each thing. A discount is taken off
     * its own line, because Paddle has no negative lines.
     *
     * @return InvoiceLine[]
     */
    public function lines(int $invoiceId): array
    {
        $lines = [];

        foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->orderBy('id')->get() as $item) {
            $key = match ($item->type) {
                'Hosting', 'PromoHosting'                                      => 'service_' . $item->relid,
                'Addon', 'PromoAddon'                                          => 'addon_' . $item->relid,
                'Domain', 'DomainRegister', 'DomainTransfer', 'PromoDomain'    => 'domain_' . $item->relid,
                default                                                        => 'item_' . $item->id,
            };

            $isDiscount = str_starts_with((string) $item->type, 'Promo');
            $name       = html_entity_decode((string) $item->description, ENT_QUOTES, 'UTF-8');
            $name       = trim((string) strtok($name, "\r\n"));

            if (!isset($lines[$key])) {
                $lines[$key] = new InvoiceLine($key, $isDiscount ? '' : $name, 0.0, (string) $item->type);
            } elseif (!$isDiscount && $lines[$key]->name === '') {
                $lines[$key] = new InvoiceLine($key, $name, $lines[$key]->amount, (string) $item->type);
            }

            $lines[$key]->amount = round($lines[$key]->amount + (float) $item->amount, 2);
        }

        return array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $line->amount != 0.0));
    }

    public function hasTransaction(string $transactionId): bool
    {
        return Capsule::table('tblaccounts')->where('gateway', Settings::GATEWAY)
            ->where('transid', $transactionId)->where('amountin', '>', 0)->exists();
    }

    /** The invoice that has this payment, or 0. */
    public function ofTransaction(string $transactionId): int
    {
        return (int) Capsule::table('tblaccounts')->where('gateway', Settings::GATEWAY)
            ->where('transid', $transactionId)->where('amountin', '>', 0)->value('invoiceid');
    }

    /** Add the payment, and check that WHMCS really did. */
    public function addPayment(int $invoiceId, string $transactionId, float $amount, float $fee): bool
    {
        if (!function_exists('addInvoicePayment')) {
            require_once ROOTDIR . '/includes/invoicefunctions.php';
        }

        addInvoicePayment($invoiceId, $transactionId, $amount, $fee, Settings::GATEWAY);

        return $this->hasTransaction($transactionId);
    }

    public function url(int $invoiceId, array $query = []): string
    {
        return $this->settings->systemUrl() . 'viewinvoice.php?' . http_build_query(['id' => $invoiceId] + $query);
    }
}
