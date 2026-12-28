<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use WHMCS\Database\Capsule;

final class Subscriptions
{
    public function __construct(private readonly string $environment)
    {
    }

    public function find(string $subscriptionId): ?object
    {
        return Capsule::table(Migrator::SUBSCRIPTIONS)->where('subscription_id', $subscriptionId)->first();
    }

    /** @return object[] Those that can still charge. */
    public function running(?int $clientId = null): array
    {
        $query = Capsule::table(Migrator::SUBSCRIPTIONS)
            ->where('environment', $this->environment)->where('status', '!=', 'canceled');

        return ($clientId === null ? $query : $query->where('client_id', $clientId))->orderBy('id')->get()->all();
    }

    public function save(string $subscriptionId, array $values): void
    {
        $now = date('Y-m-d H:i:s');

        if ($this->find($subscriptionId) !== null) {
            Capsule::table(Migrator::SUBSCRIPTIONS)->where('subscription_id', $subscriptionId)
                ->update($values + ['updated_at' => $now]);

            return;
        }

        Capsule::table(Migrator::SUBSCRIPTIONS)->insert($values + [
            'subscription_id' => $subscriptionId,
            'environment'     => $this->environment,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }
}
