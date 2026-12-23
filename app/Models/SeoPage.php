<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * SEO-заголовок и описание страницы витрины, у которой нет своей записи в базе
 * (главная, доставка, статьи и т. п.). Товары и категории хранят SEO-поля у себя.
 */
class SeoPage extends Model
{
    protected $fillable = ['path', 'label', 'seo_title', 'seo_description'];
}
