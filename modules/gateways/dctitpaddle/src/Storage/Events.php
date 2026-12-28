<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use WHMCS\Database\Capsule;

final class Events
{
    /** After this many failures a person has to look at it. */
    public const MAX_ATTEMPTS = 8;

    /** False when Paddle sent this event before. */
    public function add(array $event): bool
    {
        $now = date('Y-m-d H:i:s');

        return Capsule::table(Migrator::EVENTS)->insertOrIgnore([
            'event_id'    => (string) $event['event_id'],
            'event_type'  => (string) $event['event_type'],
            'occurred_at' => (string) ($event['occurred_at'] ?? ''),
            'payload'     => json_encode($event['data'] ?? [], JSON_UNESCAPED_SLASHES),
            'created_at'  => $now,
            'updated_at'  => $now,
        ]) > 0;
    }

    public function find(string $eventId): ?object
    {
        return Capsule::table(Migrator::EVENTS)->where('event_id', $eventId)->first();
    }

    public function done(string $eventId): void
    {
        Capsule::table(Migrator::EVENTS)->where('event_id', $eventId)
            ->update(['done_at' => date('Y-m-d H:i:s'), 'error' => '', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public function failed(string $eventId, string $error): void
    {
        Capsule::table(Migrator::EVENTS)->where('event_id', $eventId)->update([
            'attempts'   => Capsule::raw('attempts + 1'),
            'error'      => mb_substr($error, 0, 500),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return string[] Events that were saved but not handled. */
    public function waiting(int $limit): array
    {
        return Capsule::table(Migrator::EVENTS)->whereNull('done_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('updated_at', '<', date('Y-m-d H:i:s', time() - 60))
            ->orderBy('occurred_at')->limit($limit)->pluck('event_id')->all();
    }

    /** The payload has customer details, so it isn't kept for longer than needed. */
    public function prune(int $days = 60): void
    {
        Capsule::table(Migrator::EVENTS)->whereNotNull('done_at')
            ->where('done_at', '<', date('Y-m-d H:i:s', time() - $days * 86400))->delete();
    }
}
