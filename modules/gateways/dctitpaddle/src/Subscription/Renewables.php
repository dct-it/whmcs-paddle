<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Subscription;

use WHMCS\Database\Capsule;

/**
 * Reads services, addons and domains. Their own "subscriptionid" field says
 * which Paddle subscription pays for them, so WHMCS and this module can't
 * disagree about it.
 */
final class Renewables
{
    private const TABLES = ['service' => 'tblhosting', 'addon' => 'tblhostingaddons', 'domain' => 'tbldomains'];

    private const MONTHS = [
        'monthly' => 1, 'quarterly' => 3, 'semi-annually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36,
    ];

    private const ENDED = ['terminated', 'cancelled', 'fraud', 'expired', 'transferred away', 'completed'];

    public function find(string $key): ?Renewable
    {
        [$kind, $id] = array_pad(explode('_', $key, 2), 2, '');
        $row = isset(self::TABLES[$kind]) ? Capsule::table(self::TABLES[$kind])->where('id', (int) $id)->first() : null;

        return $row === null ? null : $this->make($kind, $row);
    }

    /** @return array<string,Renewable> */
    public function of(string $subscriptionId): array
    {
        $found = [];

        foreach (self::TABLES as $kind => $table) {
            foreach (Capsule::table($table)->where('subscriptionid', $subscriptionId)->get() as $row) {
                $one = $this->make($kind, $row);
                $found[$one->key] = $one;
            }
        }

        return $found;
    }

    /** @param string[] $keys */
    public function link(array $keys, string $subscriptionId): void
    {
        foreach ($keys as $key) {
            [$kind, $id] = explode('_', $key, 2);
            Capsule::table(self::TABLES[$kind])->where('id', (int) $id)->update(['subscriptionid' => $subscriptionId]);
        }
    }

    public function unlinkAll(string $subscriptionId): void
    {
        foreach (self::TABLES as $table) {
            Capsule::table($table)->where('subscriptionid', $subscriptionId)->update(['subscriptionid' => '']);
        }
    }

    /** Somebody has just ordered an upgrade of one of these services. */
    public function isBeingUpgraded(array $renewables): bool
    {
        $ids = [];

        foreach ($renewables as $one) {
            if (str_starts_with($one->key, 'service_')) {
                $ids[] = (int) substr($one->key, 8);
            }
        }

        return $ids !== [] && Capsule::table('tblupgrades')->whereIn('relid', $ids)
            ->where('status', 'Pending')->where('date', '>=', date('Y-m-d', time() - 86400))->exists();
    }

    private function make(string $kind, object $row): Renewable
    {
        $text = static fn (string $value): string => trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));

        if ($kind === 'domain') {
            return new Renewable(
                'domain_' . $row->id,
                'Domain ' . $text((string) $row->domain),
                (float) $row->recurringamount,
                (int) $row->registrationperiod * 12,
                (string) $row->nextduedate,
                (string) $row->subscriptionid,
                !in_array(strtolower((string) $row->status), self::ENDED, true) && empty($row->donotrenew),
            );
        }

        $months = self::MONTHS[strtolower((string) $row->billingcycle)] ?? 0;

        if ($kind === 'addon') {
            $name = (string) ($row->name ?: Capsule::table('tbladdons')->where('id', $row->addonid)->value('name'));

            return new Renewable(
                'addon_' . $row->id,
                $text($name),
                (float) $row->recurring,
                $months,
                (string) $row->nextduedate,
                (string) $row->subscriptionid,
                !in_array(strtolower((string) $row->status), self::ENDED, true) && !$this->cancelRequested((int) $row->hostingid),
            );
        }

        $name = $text((string) Capsule::table('tblproducts')->where('id', $row->packageid)->value('name'));

        return new Renewable(
            'service_' . $row->id,
            $name . ($row->domain ? ' - ' . $text((string) $row->domain) : ''),
            $this->withPromotion((float) $row->amount, (int) $row->promoid),
            $months,
            (string) $row->nextduedate,
            (string) $row->subscriptionid,
            !in_array(strtolower((string) $row->domainstatus), self::ENDED, true) && !$this->cancelRequested((int) $row->id),
        );
    }

    private function cancelRequested(int $serviceId): bool
    {
        return Capsule::table('tblcancelrequests')->where('relid', $serviceId)->exists();
    }

    /** The invoice has the exact amount later. This is the price to tell before that. */
    private function withPromotion(float $amount, int $promotionId): float
    {
        $promotion = $promotionId > 0 ? Capsule::table('tblpromotions')->where('id', $promotionId)->first() : null;

        if ($promotion === null || empty($promotion->recurring) || (int) $promotion->recurfor > 0) {
            return $amount;
        }

        return match ($promotion->type) {
            'Percentage'   => round($amount * (1 - (float) $promotion->value / 100), 2),
            'Fixed Amount' => max(0.0, round($amount - (float) $promotion->value, 2)),
            default        => $amount,
        };
    }
}
