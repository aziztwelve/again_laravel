<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Дополнительные контакты клиента. Основные остаются на своих местах:
        // clients.email и user_profiles (phone, telegram_user_id, vk_user_id, max_user_id).
        Schema::create('client_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('type', 16); // phone, email, telegram, vk, max
            $table->string('value');
            $table->string('normalized');
            // Только для email: писать на этот адрес вместо clients.email (вход на сайт не меняется).
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['client_id', 'type', 'normalized']);
            $table->index(['type', 'normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_contacts');
    }
};
