<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            // «1 раз на пользователя»: только после входа в аккаунт, повтор проверяется по почте.
            $table->boolean('once_per_client')->default(false)->after('max_uses');
        });
    }

    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropColumn('once_per_client');
        });
    }
};
