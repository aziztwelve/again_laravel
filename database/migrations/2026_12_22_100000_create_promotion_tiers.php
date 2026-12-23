<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ступенчатые акции: «3 товара — 10 %, 5 — 15 %, 7 — 20 %» (docs/tasks/promotions-tiered-discount.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            // gift — подарок (все прежние акции), tiered_discount — ступенчатая скидка.
            $table->string('type', 32)->default('gift')->after('id')->index();
        });

        Schema::create('promotion_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
            $table->unsignedInteger('min_quantity')->comment('От скольких штук действует ступень');
            $table->decimal('discount_percent', 5, 2);
            $table->timestamps();

            $table->unique(['promotion_id', 'min_quantity']);
        });

        // У ступенчатой акции подарка нет.
        Schema::table('promotion_usages', function (Blueprint $table) {
            $table->unsignedBigInteger('gift_product_id')->nullable()->change();
        });

        // Снимок скидки на момент заказа: пересчёт заказа не должен зависеть от того,
        // что акция закончилась или её ступени поменяли.
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('tier_promotion_id')->nullable()->after('promotion_id')
                ->constrained('promotions')->nullOnDelete();
            $table->decimal('tier_discount_percent', 5, 2)->nullable()->after('tier_promotion_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['tier_promotion_id']);
            $table->dropColumn(['tier_promotion_id', 'tier_discount_percent']);
        });

        // gift_product_id остаётся nullable: у записей ступенчатых акций подарка нет.
        Schema::dropIfExists('promotion_tiers');

        Schema::table('promotions', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn('type');
        });
    }
};
