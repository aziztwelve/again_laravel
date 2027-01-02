<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Источники посещений: канал заказа, визиты сайта и история визитов из InSales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('traffic_channel', 20)->nullable()->after('utm_link_id');
            $table->string('traffic_subchannel', 100)->nullable()->after('traffic_channel');
            $table->string('referrer_domain', 190)->nullable()->after('traffic_subchannel');
        });

        Schema::create('traffic_visits', function (Blueprint $table) {
            $table->id();
            // Случайный ключ браузера из cookie. IP и адреса страниц не храним: в них бывают личные ссылки.
            $table->char('visitor_id', 32);
            $table->string('channel', 20);
            $table->string('subchannel', 100)->nullable();
            $table->string('referrer_domain', 190)->nullable();
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $column) {
                $table->string($column, 190)->nullable();
            }
            $table->string('device', 10);
            $table->dateTime('visited_at')->index();
            $table->index(['visitor_id', 'visited_at']);
        });

        // Визиты до запуска своего учёта — дневные итоги из раздела InSales «Источники посещений».
        Schema::create('traffic_daily_visits', function (Blueprint $table) {
            $table->id();
            $table->date('date')->index();
            $table->string('channel', 20);
            $table->string('subchannel', 100)->nullable();
            $table->string('referrer_domain', 190)->nullable();
            foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $column) {
                $table->string($column, 190)->nullable();
            }
            $table->unsignedInteger('visits');
        });

        // Устройства InSales отдаёт только общим итогом за день, без разбивки по каналам.
        Schema::create('traffic_daily_devices', function (Blueprint $table) {
            $table->date('date');
            $table->string('device', 10);
            $table->unsignedInteger('visits');
            $table->primary(['date', 'device']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_daily_devices');
        Schema::dropIfExists('traffic_daily_visits');
        Schema::dropIfExists('traffic_visits');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['traffic_channel', 'traffic_subchannel', 'referrer_domain']));
    }
};
