<?php

namespace App\Models;

use App\Support\PublicUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class UtmLink extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'marketing_channel_id',
        'utm_tag_id',
        'target_url',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'slug',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(MarketingChannel::class, 'marketing_channel_id');
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(UtmTag::class, 'utm_tag_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(UtmVisit::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Публичная ссылка-трекер вида https://site/go/{slug}.
     * Именно её менеджер копирует и раздаёт в канале.
     */
    public function getTrackingUrlAttribute(): string
    {
        return rtrim((string) config('utm.tracking_base_url', config('app.url')), '/').'/go/'.$this->slug;
    }

    /**
     * UTM-параметры метки в виде полей заказа (utm_source, utm_medium, …).
     * Пустые значения не включаются. Заказ хранит их копией: карточка заказа
     * не меняется, если метку потом отредактируют.
     */
    public function orderUtmAttributes(): array
    {
        return array_filter(
            $this->only(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']),
            fn ($value) => $value !== null && $value !== ''
        );
    }

    /**
     * Целевой URL c прикреплёнными utm-параметрами (куда ведёт редирект).
     *
     * Хост приводится к актуальному домену на чтении: метки, созданные до
     * переезда, иначе увели бы клиента на выведенный из эксплуатации адрес.
     */
    public function getTargetUrlWithParamsAttribute(): string
    {
        $targetUrl = (string) PublicUrl::canonicalize($this->target_url);

        $params = array_filter([
            'utm_source' => $this->utm_source,
            'utm_medium' => $this->utm_medium,
            'utm_campaign' => $this->utm_campaign,
            'utm_content' => $this->utm_content,
            'utm_term' => $this->utm_term,
        ], fn ($value) => $value !== null && $value !== '');

        if (empty($params)) {
            return $targetUrl;
        }

        $separator = str_contains($targetUrl, '?') ? '&' : '?';

        return $targetUrl.$separator.http_build_query($params);
    }

    /**
     * Длинная ссылка для прямой раздачи.
     *
     * utm_link позволяет витрине распознать конкретную метку и передать
     * посетителя в публичный трекер. Сам трекер удалит служебный параметр
     * перед переходом на целевую страницу, но запишет визит и cookie
     * атрибуции так же, как для короткой ссылки /go/{slug}.
     */
    public function getDefaultUrlAttribute(): string
    {
        $separator = str_contains($this->target_url_with_params, '?') ? '&' : '?';

        return $this->target_url_with_params.$separator.http_build_query([
            'utm_link' => $this->slug,
        ]);
    }
}
