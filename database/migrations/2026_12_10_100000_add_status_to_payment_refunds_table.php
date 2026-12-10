<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Возврат через API CloudPayments (особенно по СБП) асинхронный: ответ «принято» не значит «деньги вернулись».
        // pending — отправлен в банк, completed — подтверждён, declined — банк отказал. Все прежние записи — completed.
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->string('status', 20)->default('completed')->after('kind')->index();
            $table->text('failure_reason')->nullable()->after('reason');
            $table->timestamp('status_checked_at')->nullable()->after('failure_reason');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropColumn(['status', 'failure_reason', 'status_checked_at']);
        });
    }
};
