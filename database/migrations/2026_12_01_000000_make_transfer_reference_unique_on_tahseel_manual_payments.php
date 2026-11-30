<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tahseel_manual_payments', function (Blueprint $table): void {
            // One transfer reference settles one payment, so a customer cannot
            // reuse a single receipt number on two orders.
            $table->unique('transfer_reference');
        });
    }

    public function down(): void
    {
        Schema::table('tahseel_manual_payments', function (Blueprint $table): void {
            $table->dropUnique(['transfer_reference']);
        });
    }
};
