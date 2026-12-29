<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Item types hold what the free-text product catalogue never did: a size, a weight,
     * a guide price, a usual goods value and a duty rate. A product points at one and may
     * override the size with its own.
     */
    public function up(): void
    {
        Schema::create('item_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('group', 40)->index();
            $table->string('icon', 60)->nullable();
            $table->decimal('length_in', 8, 2)->nullable();
            $table->decimal('width_in', 8, 2)->nullable();
            $table->decimal('height_in', 8, 2)->nullable();
            $table->decimal('weight_lb', 9, 2)->nullable();
            $table->boolean('stackable')->default(true);
            $table->decimal('price_usd', 10, 2)->nullable()->comment('Guide shipping charge for one, shown publicly');
            $table->decimal('typical_value_usd', 10, 2)->nullable()->comment('Assumed goods value when none is declared');
            $table->decimal('duty_percent', 5, 2)->default(20);
            $table->boolean('is_vehicle')->default(false);
            $table->boolean('is_goods')->default(true)->comment('False for fees and charges: no size, no tax');
            $table->boolean('show_on_website')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignUuid('item_type_id')->nullable()->after('category')->constrained('item_types')->nullOnDelete();
            $table->decimal('length_in', 8, 2)->nullable()->after('item_type_id');
            $table->decimal('width_in', 8, 2)->nullable()->after('length_in');
            $table->decimal('height_in', 8, 2)->nullable()->after('width_in');
            $table->timestamp('size_reviewed_at')->nullable()->after('height_in');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('item_type_id');
            $table->dropColumn(['length_in', 'width_in', 'height_in', 'size_reviewed_at']);
        });

        Schema::dropIfExists('item_types');
    }
};
