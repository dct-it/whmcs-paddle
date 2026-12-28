<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Payment;

use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Invoice\InvoiceLine;
use DCTIT\Paddle\Subscription\Renewable;

/** Turns invoice lines into items of a Paddle payment. */
final class ItemBuilder
{
    private const MAX_ITEMS = 100;

    /**
     * @param InvoiceLine[] $lines
     * @return array[] Items that add up to exactly $amount.
     */
    public static function once(int $invoiceId, array $lines, float $amount): array
    {
        $sum     = round(array_sum(array_map(static fn (InvoiceLine $line): float => $line->amount, $lines)), 2);
        $simple  = $lines !== [] && count($lines) <= self::MAX_ITEMS && $sum === round($amount, 2)
            && array_filter($lines, static fn (InvoiceLine $line): bool => $line->amount < 0) === [];

        // Account credit, a part payment or a separate discount can't be shown
        // line by line, so the whole invoice becomes one item.
        if (!$simple) {
            return [self::item('Invoice #' . $invoiceId, $amount, $invoiceId)];
        }

        return array_map(
            static fn (InvoiceLine $line): array => self::item($line->name, $line->amount, $invoiceId),
            $lines
        );
    }

    /**
     * The first payment of a subscription. Recurring items have the price of
     * the next periods, so the customer sees it before agreeing. The difference
     * to today's amount is a one-time discount or a one-time item.
     *
     * @param InvoiceLine[]           $lines
     * @param array<string,Renewable> $covers
     * @return array{0:array[],1:int} The items, and the discount in cents.
     */
    public static function automatic(int $invoiceId, array $lines, array $covers, float $amount): array
    {
        $cycle = Renewable::cycle(reset($covers)->months);
        $items = [];
        $sum   = 0;
        $add   = static function (string $name, float $price, ?array $cycle) use (&$items, &$sum, $invoiceId): void {
            if ($price > 0) {
                $items[] = self::item($name, $price, $invoiceId, $cycle);
                $sum    += (int) self::cents($price);
            }
        };

        foreach ($lines as $line) {
            $one = $covers[$line->key] ?? null;

            if ($one !== null) {
                $add($one->name, $one->amount, $cycle);
                $add($line->name . ' (first payment)', round($line->amount - $one->amount, 2), null);
            } else {
                $add($line->name, $line->amount, $line->type === 'dctitgatewayfee' ? $cycle : null);
            }
        }

        $difference = $sum - (int) self::cents($amount);

        if ($difference < 0) {
            $add('Invoice #' . $invoiceId, -$difference / 100, null);
        }

        return [$items, max(0, $difference)];
    }

    /** @param array{interval:string,frequency:int}|null $cycle For automatic payments. */
    public static function item(string $name, float $amount, int $invoiceId, ?array $cycle = null): array
    {
        $label = $invoiceId > 0 ? 'Invoice #' . $invoiceId : 'Renewal';
        $name  = mb_substr($name !== '' ? $name : $label, 0, 150);

        return [
            'quantity' => 1,
            'price'    => [
                'description'   => $label,
                'name'          => $label,
                'billing_cycle' => $cycle,
                // Tax on top, whatever the setting in the Paddle account is.
                'tax_mode'      => 'external',
                'unit_price'    => [
                    'amount'        => self::cents($amount),
                    'currency_code' => Settings::CURRENCY,
                ],
                // Without this the customer could change 1 to anything up to 100.
                'quantity'      => ['minimum' => 1, 'maximum' => 1],
                'product'       => ['name' => $name, 'tax_category' => 'website-hosting'],
            ],
        ];
    }

    public static function cents(float $amount): string
    {
        return (string) (int) round($amount * 100);
    }

    public static function money(string|int|null $cents): float
    {
        return round((int) $cents / 100, 2);
    }
}
