<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('renames the old Tahseel manual tables in place and keeps their rows', function (): void {
    $migrations = glob(__DIR__.'/../../database/migrations/*.php');
    sort($migrations);

    // An install made under the old name: old tables, one row each.
    Schema::create('tahseel_manual_payments', function ($table): void {
        $table->id();
        $table->string('reference', 40)->unique();
        $table->string('transfer_reference', 120)->nullable()->unique();
    });
    Schema::create('tahseel_manual_events', function ($table): void {
        $table->id();
        $table->string('event', 32);
    });
    DB::table('tahseel_manual_payments')->insert(['reference' => 'REF1', 'transfer_reference' => 'T1']);
    DB::table('tahseel_manual_events')->insert(['event' => 'created']);

    foreach ($migrations as $file) {
        (require $file)->up();
    }

    expect(Schema::hasTable('tahseel_manual_payments'))->toBeFalse()
        ->and(Schema::hasTable('tahseel_manual_events'))->toBeFalse()
        ->and(DB::table('paykit_manual_payments')->value('reference'))->toBe('REF1')
        ->and(DB::table('paykit_manual_events')->value('event'))->toBe('created');
});
