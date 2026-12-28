<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use WHMCS\Database\Capsule;

/** Refunds and chargebacks. Paddle calls both "adjustments". */
final class Adjustments
{
    public function find(string $adjustmentId): ?object
    {
        return Capsule::table(Migrator::ADJUSTMENTS)->where('adjustment_id', $adjustmentId)->first();
    }

    public function save(string $adjustmentId, array $values): void
    {
        $now = date('Y-m-d H:i:s');

        if ($this->find($adjustmentId) !== null) {
            Capsule::table(Migrator::ADJUSTMENTS)->where('adjustment_id', $adjustmentId)
                ->update($values + ['updated_at' => $now]);

            return;
        }

        Capsule::table(Migrator::ADJUSTMENTS)->insert($values + [
            'adjustment_id' => $adjustmentId,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
    }
}
