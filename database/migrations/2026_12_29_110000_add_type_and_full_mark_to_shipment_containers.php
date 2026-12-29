<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The size of each container, and staff's own word that it is full, for the Container Load page.
     */
    public function up(): void
    {
        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->string('container_type', 10)->default('40hc')->after('container_year')->comment('Key in config/containers.php');
            $table->timestamp('marked_full_at')->nullable()->after('container_type');
        });
    }

    public function down(): void
    {
        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->dropColumn(['container_type', 'marked_full_at']);
        });
    }
};
