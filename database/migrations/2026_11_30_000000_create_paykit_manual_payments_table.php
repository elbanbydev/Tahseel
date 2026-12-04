<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Installed under the old Tahseel name: keep the rows, take the new name.
        if (Schema::hasTable('tahseel_manual_payments') && ! Schema::hasTable('paykit_manual_payments')) {
            Schema::rename('tahseel_manual_payments', 'paykit_manual_payments');

            return;
        }

        Schema::create('paykit_manual_payments', function (Blueprint $table): void {
            $table->id();

            // Our own code, handed to the customer. Unique and unguessable, so
            // it doubles as the capability to submit a transfer reference.
            $table->string('reference', 40)->unique();

            $table->string('method', 40);
            $table->string('method_label', 80);
            $table->string('account', 120);

            $table->string('status', 24)->index();
            $table->string('merchant_reference', 100)->index();

            // Money is stored as an integer of minor units, never a float.
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);

            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 40)->nullable();
            $table->string('customer_email', 190)->nullable();

            $table->string('transfer_reference', 120)->nullable();
            $table->string('proof_path', 255)->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('decided_at')->nullable();
            $table->string('decided_by', 120)->nullable();
            $table->string('decision_note', 500)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paykit_manual_payments');
    }
};
