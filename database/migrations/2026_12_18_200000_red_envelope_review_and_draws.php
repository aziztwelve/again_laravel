<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Акция «Красный конверт», этап Б: пометка «нужно решение менеджера» у выдачи (возврат, правка заказа),
 * клиенты, которых выдача привязала к промокоду (для отзыва), и журнал розыгрышей призов.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('red_envelope_issues', function (Blueprint $table) {
            // После возврата или правки заказа остаток товаров ниже порога: менеджер решает, отзывать ли сертификат.
            $table->boolean('needs_review')->default(false)->after('keep');
            $table->string('review_note')->nullable()->after('needs_review');
            // Клиенты, привязанные к промокоду этой выдачей: при отзыве их отвязываем.
            $table->json('linked_client_ids')->nullable()->after('review_note');
        });

        Schema::create('red_envelope_draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('red_envelope_id')->constrained('red_envelopes')->cascadeOnDelete();
            $table->foreignId('drawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('drawn_at');
            $table->unsignedTinyInteger('winners_count');
            $table->unsignedTinyInteger('reserves_count');
            $table->unsignedInteger('participants_count');
            // Победители и запасные: [{place, position, number, issue_id, order_id, client_id}, ...]
            $table->json('result');
            // Снимок списка участников на момент розыгрыша: [[номер, issue_id, order_id, client_id], ...]
            $table->json('participants');
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['red_envelope_id', 'drawn_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('red_envelope_draws');
        Schema::table('red_envelope_issues', function (Blueprint $table) {
            $table->dropColumn(['needs_review', 'review_note', 'linked_client_ids']);
        });
    }
};
