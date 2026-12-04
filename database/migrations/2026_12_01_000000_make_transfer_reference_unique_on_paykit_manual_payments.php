<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A table renamed from the old Tahseel install already has this index.
        foreach (Schema::getIndexes('paykit_manual_payments') as $index) {
            if ($index['unique'] && $index['columns'] === ['transfer_reference']) {
                return;
            }
        }

        Schema::table('paykit_manual_payments', function (Blueprint $table): void {
            // One transfer reference settles one payment, so a customer cannot
            // reuse a single receipt number on two orders.
            $table->unique('transfer_reference');
        });
    }

    public function down(): void
    {
        Schema::table('paykit_manual_payments', function (Blueprint $table): void {
            $table->dropUnique(['transfer_reference']);
        });
    }
};
