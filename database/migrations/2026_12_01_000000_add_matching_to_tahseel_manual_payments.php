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
            // What the customer is asked to transfer when unique-amount tagging is on.
            $table->unsignedBigInteger('payable_minor')->nullable()->index();
            $table->timestamp('matched_at')->nullable();
            $table->string('matched_via', 24)->nullable();
            // The wallet or bank receipt number. Unique, so one receipt settles one payment.
            $table->string('receipt_number', 80)->nullable()->unique();
        });

        // A log of every forwarded transfer text. It keeps a fingerprint and the
        // fields that were read from it, never the text itself.
        Schema::create('tahseel_manual_incoming', function (Blueprint $table): void {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('method', 40)->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->string('sender', 120)->nullable();
            $table->string('receipt_number', 80)->nullable();
            $table->string('outcome', 24)->index();
            $table->string('payment_reference', 40)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tahseel_manual_incoming');

        Schema::table('tahseel_manual_payments', function (Blueprint $table): void {
            $table->dropUnique(['receipt_number']);
            $table->dropIndex(['payable_minor']);
            $table->dropColumn(['payable_minor', 'matched_at', 'matched_via', 'receipt_number']);
        });
    }
};
