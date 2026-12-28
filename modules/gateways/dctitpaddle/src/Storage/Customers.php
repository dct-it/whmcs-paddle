<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use WHMCS\Database\Capsule;

final class Customers
{
    public function __construct(private readonly string $environment)
    {
    }

    public function find(int $clientId): ?object
    {
        return Capsule::table(Migrator::CUSTOMERS)
            ->where('client_id', $clientId)->where('environment', $this->environment)->first();
    }

    public function save(int $clientId, array $values): void
    {
        $now   = date('Y-m-d H:i:s');
        $query = Capsule::table(Migrator::CUSTOMERS)
            ->where('client_id', $clientId)->where('environment', $this->environment);

        if ((clone $query)->exists()) {
            $query->update($values + ['updated_at' => $now]);

            return;
        }

        Capsule::table(Migrator::CUSTOMERS)->insert($values + [
            'client_id'   => $clientId,
            'environment' => $this->environment,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    public function forget(int $clientId): void
    {
        Capsule::table(Migrator::CUSTOMERS)
            ->where('client_id', $clientId)->where('environment', $this->environment)->delete();
    }
}
