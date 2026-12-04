<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Менеджер берёт деньги за доставку, даже если положена бесплатная (например, экспресс).
            $table->boolean('delivery_cost_manual')->default(false)->after('delivery_cost_original');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('delivery_cost_manual');
        });
    }
};
