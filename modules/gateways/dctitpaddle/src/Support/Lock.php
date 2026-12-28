<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Support;

use WHMCS\Database\Capsule;

/**
 * One at a time, across requests. The webhook, the returning customer and the
 * cron can all reach the same payment at the same moment.
 */
final class Lock
{
    public static function run(string $name, callable $work, int $waitSeconds = 15): mixed
    {
        $connection = Capsule::connection();
        $key        = 'dctitpaddle_' . $name;

        if ((int) $connection->selectOne('SELECT GET_LOCK(?, ?) AS got', [$key, $waitSeconds])->got !== 1) {
            throw new \RuntimeException('Another request is still working on ' . $name . '.');
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS done', [$key]);
        }
    }
}
