<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Guest checkout: a guest's order hangs off a login-less user row, and the guest
     * comes back to it with the random token on the order group.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_guest')->default(false)->index();
            $table->string('guest_email')->nullable();
        });

        Schema::table('ecommerce_order_groups', function (Blueprint $table) {
            $table->string('guest_access_token', 64)->nullable()->unique();
            $table->string('guest_cart_key', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_order_groups', function (Blueprint $table) {
            $table->dropUnique(['guest_access_token']);
            $table->dropIndex(['guest_cart_key']);
            $table->dropColumn(['guest_access_token', 'guest_cart_key']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_guest']);
            $table->dropColumn(['is_guest', 'guest_email']);
        });
    }
};
