<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Доплата по оплаченному заказу (docs/tasks/order-edit-scenarios.md, п. 3.4).
 *
 * payments.kind: payment — обычная оплата заказа, topup — доплата остатка.
 * orders.topup_requested_at: менеджер отправил клиенту ссылку на доплату. Пока метки нет, оплатить
 * оплаченный заказ нельзя (иначе у 275 старых заказов с расхождением клиент увидел бы кнопку «Доплатить»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('kind', 16)->default('payment')->after('provider');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('topup_requested_at')->nullable();
            $table->unsignedBigInteger('topup_requested_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['topup_requested_at', 'topup_requested_by']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
