<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Возвраты по платежам. Один платёж может вернуться частями, поэтому сумма возврата
 * хранится не счётчиком в payments, а записями: так возврат, подтверждённый и ответом API,
 * и вебхуком провайдера, не задваивается (provider_refund_id уникален).
 *
 * source: api — вернули из админки через API провайдера; webhook — провайдер сообщил сам;
 *         manual — менеджер отметил возврат, сделанный в кабинете провайдера;
 *         legacy — платёж, помеченный возвращённым до появления этой таблицы (вернулась вся сумма).
 *
 * См. docs/tasks/order-edit-scenarios.md, раздел 3.2-3.3.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('source', 16);
            $table->string('provider_refund_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->json('provider_data')->nullable();
            $table->timestamps();

            $table->unique('provider_refund_id');
            $table->index(['order_id', 'payment_id']);
        });

        // Платежи, помеченные «Возвращён» раньше: вернулась вся сумма платежа.
        DB::statement(
            "INSERT INTO payment_refunds (payment_id, order_id, amount, source, created_at, updated_at)
             SELECT id, order_id, amount, 'legacy', COALESCE(updated_at, NOW()), NOW()
             FROM payments
             WHERE status = 'refunded' AND deleted_at IS NULL"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
