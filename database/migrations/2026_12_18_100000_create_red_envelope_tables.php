<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Акция «Красный конверт»: конверт (период, порог, тексты письма), его подарки
 * (общие промокоды с весом и потолком выдач) и журнал выдач по заказам.
 * См. docs/tasks/red-envelope.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('red_envelopes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->dateTime('starts_at')->nullable();
            // Окончание включительно: 00:00:00 превращается в 23:59:59 (NormalizesInclusiveEndDate).
            $table->dateTime('ends_at')->nullable();
            // Запас на задержку подтверждения платежа: paid_at — момент вебхука, а не оплаты клиентом.
            $table->unsignedSmallInteger('paid_grace_minutes')->default(60);
            $table->boolean('is_active')->default(false);
            $table->decimal('min_order_amount', 12, 2);
            $table->string('email_link_url')->nullable();
            $table->string('email_button_label')->nullable();
            $table->text('email_prize_text')->nullable();
            $table->text('email_footnote')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        Schema::create('red_envelope_gifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('red_envelope_id')->constrained('red_envelopes')->cascadeOnDelete();
            $table->foreignId('promo_code_id')->constrained('promo_codes');
            $table->unsignedSmallInteger('weight')->default(1);
            $table->unsignedInteger('drop_limit')->nullable();
            $table->unsignedInteger('drops_count')->default(0);
            $table->string('email_subject')->nullable();
            $table->string('email_preheader')->nullable();
            $table->text('email_intro')->nullable();
            $table->text('email_body')->nullable();
            $table->string('email_signoff')->nullable();
            // Путь картинки сертификата относительно public/img/email витрины.
            $table->string('email_image')->nullable();
            $table->timestamps();

            $table->unique(['red_envelope_id', 'promo_code_id']);
        });

        Schema::create('red_envelope_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('red_envelope_id')->constrained('red_envelopes')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('red_envelope_gift_id')->nullable()->constrained('red_envelope_gifts')->nullOnDelete();
            // issued — подарок выдан; no_gift — заказ подходит под акцию, но подарки исчерпаны; revoked — отозван.
            $table->string('status', 16)->default('issued');
            $table->string('email')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason')->nullable();
            // Менеджер решил оставить подарок, даже если после возврата заказ ниже порога.
            $table->boolean('keep')->default(false);
            $table->string('note')->nullable();
            $table->timestamps();

            // Один заказ — один конверт, даже если событие оплаты придёт повторно.
            $table->unique(['red_envelope_id', 'order_id']);
            $table->index(['client_id', 'status']);
        });

        // Минимальная сумма товаров заказа для применения промокода (проверка включается отдельно).
        if (! Schema::hasColumn('promo_codes', 'min_order_amount')) {
            Schema::table('promo_codes', function (Blueprint $table) {
                $table->decimal('min_order_amount', 12, 2)->nullable()->after('max_uses');
            });
        }

        // Шаблон «red_envelope» для общих промокодов-сертификатов: колонка была enum('birthday','regular').
        DB::statement("ALTER TABLE promo_codes MODIFY template_type ENUM('birthday','regular','red_envelope') NOT NULL DEFAULT 'regular'");
    }

    public function down(): void
    {
        DB::table('promo_codes')->where('template_type', 'red_envelope')->update(['template_type' => 'regular']);
        DB::statement("ALTER TABLE promo_codes MODIFY template_type ENUM('birthday','regular') NOT NULL DEFAULT 'regular'");

        if (Schema::hasColumn('promo_codes', 'min_order_amount')) {
            Schema::table('promo_codes', function (Blueprint $table) {
                $table->dropColumn('min_order_amount');
            });
        }
        Schema::dropIfExists('red_envelope_issues');
        Schema::dropIfExists('red_envelope_gifts');
        Schema::dropIfExists('red_envelopes');
    }
};
