<?php

namespace App\Console\Commands;

use App\Models\Image;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;

/**
 * Переводит загруженные раньше PNG и JPEG товаров в WebP. Исходные файлы остаются на диске:
 * на них могут ссылаться отправленные письма.
 */
class ConvertProductImagesToWebp extends Command
{
    protected $signature = 'images:convert-webp {--dry-run : Только показать, что изменится}';

    protected $description = 'Convert product PNG/JPEG images to WebP';

    private const SIZES = ['original', 'lg', 'md', 'sm'];

    public function handle(): int
    {
        $directory = storage_path('app/public/products');
        $manager = new ImageManager(new Driver());
        $before = $after = $converted = $skipped = 0;

        $paths = Image::query()
            ->whereIn('item_type', [Product::class, ProductVariant::class])
            ->whereNotNull('path')
            ->distinct()
            ->pluck('path')
            ->filter(fn (string $path) => preg_match('/\.(png|jpe?g)$/i', $path) && !str_contains($path, '/'));

        foreach ($paths as $path) {
            $newPath = preg_replace('/\.(png|jpe?g)$/i', '.webp', $path);
            $sources = array_map(fn ($size) => "{$directory}/{$size}_{$path}", self::SIZES);

            if (array_filter($sources, fn ($file) => !is_file($file)) || Image::where('path', $newPath)->exists()) {
                $this->warn("Пропущено: {$path}");
                $skipped++;
                continue;
            }

            if ($this->option('dry-run')) {
                $before += array_sum(array_map('filesize', $sources));
                $converted++;
                continue;
            }

            try {
                foreach (self::SIZES as $size) {
                    $source = "{$directory}/{$size}_{$path}";
                    $target = "{$directory}/{$size}_{$newPath}";
                    $manager->read($source)->toWebp(82)->save($target);
                    @chmod($target, 0644);
                    $before += filesize($source);
                    $after += filesize($target);
                }
            } catch (\Throwable $e) {
                $this->warn("Не удалось: {$path} – {$e->getMessage()}");
                $skipped++;
                continue;
            }

            // Путь меняем, только когда готовы все размеры.
            Image::where('path', $path)->update(['path' => $newPath]);
            $converted++;
        }

        $this->info(sprintf(
            '%s: %d, пропущено: %d, было %.1f МБ%s',
            $this->option('dry-run') ? 'Будет переведено' : 'Переведено',
            $converted,
            $skipped,
            $before / 1048576,
            $this->option('dry-run') ? '' : sprintf(', стало %.1f МБ', $after / 1048576),
        ));

        return self::SUCCESS;
    }
}
