<?php

use App\Support\Seo\SeoDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SEO-поля товаров, категорий и страниц, подписи к фото, средняя посадка
 * (docs/tasks/seo-basics.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            // updated_at меняется при каждой синхронизации остатков, для lastmod
            // в sitemap.xml нужна дата изменения содержимого карточки.
            $table->timestamp('content_updated_at')->nullable();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
        });

        Schema::table('images', function (Blueprint $table) {
            $table->string('alt')->nullable();
        });

        Schema::create('seo_pages', function (Blueprint $table) {
            $table->id();
            $table->string('path')->unique();
            $table->string('label');
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE products MODIFY fit_type ENUM('low','medium','tall') NULL");

        $this->fill();
    }

    private function fill(): void
    {
        $now = now();

        // Прежняя дата правок неизвестна; с этой выкладкой карточки действительно меняются.
        DB::table('products')->whereNull('content_updated_at')->update(['content_updated_at' => $now]);

        foreach (['products' => SeoDefaults::PRODUCTS, 'categories' => SeoDefaults::CATEGORIES] as $table => $texts) {
            foreach ($texts as $slug => [$title, $description]) {
                DB::table($table)->where('slug', $slug)->whereNull('seo_title')->update(['seo_title' => $title]);
                DB::table($table)->where('slug', $slug)->whereNull('seo_description')->update(['seo_description' => $description]);
            }
        }

        foreach (SeoDefaults::PAGES as $path => [$label, $title, $description]) {
            DB::table('seo_pages')->insertOrIgnore([
                'path' => $path,
                'label' => mb_substr($label, 0, 255),
                'seo_title' => $title,
                'seo_description' => $description,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // По ТЗ у Comfort средняя посадка; в базе стояла «высокая», потому что средней не было.
        DB::table('products')
            ->where('slug', 'menstrualnye-trusy-comfort-again')
            ->where('fit_type', 'tall')
            ->update(['fit_type' => 'medium']);
    }

    public function down(): void
    {
        DB::table('products')->where('fit_type', 'medium')->update(['fit_type' => 'tall']);
        DB::statement("ALTER TABLE products MODIFY fit_type ENUM('low','tall') NULL");

        Schema::dropIfExists('seo_pages');
        Schema::table('images', fn (Blueprint $table) => $table->dropColumn('alt'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['seo_title', 'seo_description']));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['seo_title', 'seo_description', 'content_updated_at']));
    }
};
