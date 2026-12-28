<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Storage;

use Illuminate\Database\Schema\Blueprint;
use WHMCS\Database\Capsule;

/** Makes the module's tables. Runs from the settings page, so installing is only copying files. */
final class Migrator
{
    public const CUSTOMERS     = 'mod_dctitpaddle_customers';
    public const TRANSACTIONS  = 'mod_dctitpaddle_transactions';
    public const EVENTS        = 'mod_dctitpaddle_events';
    public const ADJUSTMENTS   = 'mod_dctitpaddle_adjustments';
    public const SUBSCRIPTIONS = 'mod_dctitpaddle_subscriptions';

    public static function installed(): bool
    {
        return Capsule::schema()->hasTable(self::SUBSCRIPTIONS);
    }

    public static function migrate(): void
    {
        $schema = Capsule::schema();

        // One row for each WHMCS client. This is what keeps Paddle at one
        // customer and one address per client.
        if (!$schema->hasTable(self::CUSTOMERS)) {
            $schema->create(self::CUSTOMERS, static function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('client_id');
                $table->string('environment', 12);
                $table->string('customer_id', 40)->index();
                $table->string('customer_hash', 40);
                // 0: the customer was in Paddle already, found by email.
                $table->boolean('made_here')->default(true);
                $table->string('address_id', 40)->nullable();
                $table->string('address_hash', 40)->nullable();
                $table->string('business_id', 40)->nullable();
                $table->string('business_hash', 40)->nullable();
                $table->timestamps();
                $table->unique(['client_id', 'environment']);
            });
        }

        if (!$schema->hasTable(self::TRANSACTIONS)) {
            $schema->create(self::TRANSACTIONS, static function (Blueprint $table): void {
                $table->increments('id');
                $table->string('transaction_id', 40)->unique();
                $table->string('environment', 12);
                $table->unsignedInteger('invoice_id')->index();
                $table->unsignedInteger('client_id')->index();
                $table->string('state', 12)->index();
                // once: a single payment. auto: starts automatic payments. renewal: made by Paddle.
                $table->string('kind', 12)->default('once');
                $table->string('subscription_id', 40)->nullable()->index();
                // What an automatic payment covers, as JSON: ["service_12"].
                $table->text('covers')->nullable();
                $table->string('fingerprint', 40)->default('');
                $table->decimal('amount', 16, 2);
                $table->decimal('tax', 16, 2)->nullable();
                $table->decimal('charged', 16, 2)->nullable();
                $table->decimal('fee', 16, 2)->nullable();
                $table->string('currency', 3);
                $table->dateTime('checked_at')->nullable();
                $table->dateTime('settled_at')->nullable();
                $table->timestamps();
            });
        }

        // Webhooks are saved first and handled after Paddle has its answer.
        if (!$schema->hasTable(self::EVENTS)) {
            $schema->create(self::EVENTS, static function (Blueprint $table): void {
                $table->increments('id');
                $table->string('event_id', 40)->unique();
                $table->string('event_type', 60);
                $table->string('occurred_at', 40);
                $table->mediumText('payload');
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->dateTime('done_at')->nullable()->index();
                $table->string('error', 500)->default('');
                $table->timestamps();
            });
        }

        if (!$schema->hasTable(self::ADJUSTMENTS)) {
            $schema->create(self::ADJUSTMENTS, static function (Blueprint $table): void {
                $table->increments('id');
                $table->string('adjustment_id', 40)->unique();
                $table->string('transaction_id', 40)->index();
                $table->unsignedInteger('invoice_id')->default(0)->index();
                $table->string('action', 30);
                $table->string('status', 20);
                $table->decimal('amount', 16, 2);
                $table->decimal('tax', 16, 2)->default(0);
                $table->boolean('from_whmcs')->default(false);
                $table->timestamps();
            });
        }

        if (!$schema->hasTable(self::SUBSCRIPTIONS)) {
            $schema->create(self::SUBSCRIPTIONS, static function (Blueprint $table): void {
                $table->increments('id');
                $table->string('subscription_id', 40)->unique();
                $table->string('environment', 12);
                $table->unsignedInteger('client_id')->index();
                $table->string('status', 12)->index();
                $table->string('cycle_interval', 8);
                $table->unsignedSmallInteger('cycle_frequency');
                $table->decimal('amount', 16, 2)->default(0);
                $table->dateTime('next_billed_at')->nullable();
                // The invoice that the next charge was set from, and how it was set.
                $table->unsignedInteger('prepared_invoice_id')->default(0);
                $table->dateTime('prepared_for')->nullable();
                $table->string('card', 60)->default('');
                $table->string('fingerprint', 40)->default('');
                $table->boolean('cancel_requested')->default(false);
                $table->string('updated_event_at', 40)->default('');
                $table->timestamps();
            });
        }
    }
}
