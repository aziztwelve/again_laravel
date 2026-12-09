<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вид возврата. balance — возврат разницы после изменения суммы заказа (входит в «Расчёты»).
 * compensation — компенсация клиенту у отгруженного заказа без изменения суммы (забытый промокод и т.п.):
 * деньги ушли клиенту, но долгом заказа это не становится. См. docs/tasks/order-edit-scenarios.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->string('kind', 16)->default('balance')->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
