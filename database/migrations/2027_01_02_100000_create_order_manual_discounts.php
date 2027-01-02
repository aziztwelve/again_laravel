<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Разовые ручные скидки заказа: менеджер задаёт название, значение и % или ₽ прямо в заказе.
 *
 * Живут только в своём заказе и в общий список скидок (`discounts`) не попадают.
 * `order_items.manual_discount` — доля разовых скидок в цене одной штуки (она уже входит в `discount`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_manual_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 20); // percentage | fixed
            $table->decimal('value', 12, 2);
            $table->decimal('applied_amount', 12, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('manual_discount', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('manual_discount');
        });
        Schema::dropIfExists('order_manual_discounts');
    }
};
