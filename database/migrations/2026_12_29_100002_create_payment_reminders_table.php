<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per reminder stage per shipment. The unique key is what guarantees nobody is
     * sent the same reminder twice, even if a scheduled run overlaps or is repeated.
     */
    public function up(): void
    {
        Schema::create('payment_reminders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('stage', 60);
            $table->decimal('balance_usd', 10, 2)->default(0);
            $table->foreignUuid('sent_by')->nullable();
            $table->dateTime('sent_at');
            $table->timestamps();

            $table->unique(['shipment_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reminders');
    }
};
