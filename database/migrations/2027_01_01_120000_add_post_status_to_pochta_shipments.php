<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Статус отправления, как раздел в кабинете Почты (PochtaShipment::POST_STATUSES), и последняя операция из трекинга.
        Schema::table('pochta_shipments', function (Blueprint $table) {
            $table->string('post_status', 20)->default('new')->after('state')->index();
            $table->string('post_operation')->nullable()->after('post_status');
            $table->timestamp('post_operation_at')->nullable()->after('post_operation');
            // Когда последний раз спрашивали Почту и когда отслеживать стало нечего (вручено или вернулось).
            $table->timestamp('tracked_at')->nullable()->after('post_operation_at');
            $table->timestamp('tracking_finished_at')->nullable()->after('tracked_at');
        });
    }

    public function down(): void
    {
        Schema::table('pochta_shipments', function (Blueprint $table) {
            $table->dropColumn(['post_status', 'post_operation', 'post_operation_at', 'tracked_at', 'tracking_finished_at']);
        });
    }
};
