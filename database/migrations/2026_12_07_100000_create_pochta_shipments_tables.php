<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Партии, которые менеджеры собрали в админке (см. PochtaShipmentService). Имя партии — идентификатор в Почте.
        Schema::create('pochta_batches', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->date('sending_date')->nullable();
            $table->string('mail_type')->nullable();
            $table->string('mail_category')->nullable();
            $table->unsignedSmallInteger('shipments_count')->default(0);
            // CREATED, FROZEN, ACCEPTED, SENT, ARCHIVED — как в справочнике «Статусы партии» Почты.
            $table->string('status')->default('CREATED')->index();
            $table->timestamp('f103_sent_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Одно отправление на заказ. Строка нужна, пока заказ в «Новых» или в партии; удаление из Почты удаляет строку.
        Schema::create('pochta_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            // Внутренний идентификатор отправления в Почте (result-id) и номер заказа, который мы ей передали.
            $table->unsignedBigInteger('backlog_id')->nullable()->index();
            $table->string('order_num');
            // ШПИ: ставится при формировании партии, поэтому до неё может быть пустым.
            $table->string('barcode')->nullable()->index();
            // created — заказ в «Новых» кабинета Почты, in_batch — партия сформирована, shipped — партия принята в отделении.
            $table->string('state')->default('created')->index();
            $table->string('batch_name')->nullable()->index();
            $table->string('mail_type');
            $table->string('mail_category');
            $table->unsignedInteger('mass');
            // Объявленная ценность в копейках, как её принимает API Почты.
            $table->unsignedBigInteger('declared_value')->default(0);
            // Что именно ушло в Почту (без секретов): нужно, чтобы разобраться, почему отправление выглядит так.
            $table->json('request')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pochta_shipments');
        Schema::dropIfExists('pochta_batches');
    }
};
