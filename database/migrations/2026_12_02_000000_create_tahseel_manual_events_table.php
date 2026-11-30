<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An append-only trail of what happened to each manual payment and who
        // did it. The package only ever inserts into it.
        Schema::create('tahseel_manual_events', function (Blueprint $table): void {
            $table->id();
            $table->string('payment_reference', 40)->index();
            $table->string('event', 32)->index();
            $table->string('actor', 120);
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tahseel_manual_events');
    }
};
