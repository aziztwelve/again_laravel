<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\UtmLink;
use App\Models\UtmVisit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;

class UtmRedirectController extends Controller
{
    /**
     * Редирект-трекер: GET /go/{slug}.
     *
     * 1. Находит метку по slug (иначе 404).
     *    Если метка выключена — редиректит на главную без атрибуции.
     * 2. Пишет посещение в utm_visits.
     * 3. Ставит куку utm_link_id (окно атрибуции, настройки — config/utm.php).
     * 4. 302-redirect на целевой URL с utm-параметрами.
     */
    public function handle(Request $request, string $slug): RedirectResponse
    {
        $link = UtmLink::where('slug', $slug)->firstOrFail();

        if (! $link->is_active) {
            return redirect()->away($this->homeUrl());
        }

        $ip = $request->ip();
        $userAgent = $request->userAgent();
        $referrer = $request->headers->get('referer');

        // Статистика не должна мешать переходу: при ошибке записи посетитель всё равно попадает на сайт.
        try {
            UtmVisit::create([
                'utm_link_id' => $link->id,
                'visited_at' => now(),
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                // В колонке 255 символов, а из Instagram и рекламы адрес бывает длиннее.
                'referrer' => $referrer === null ? null : mb_substr($referrer, 0, 255),
                // Хэш для подсчёта уникальных посещений (решение #4).
                'visitor_hash' => hash('sha256', $ip.'|'.$userAgent),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        $cfg = config('utm.attribution');

        // Кука атрибуции. domain/sameSite/secure берём из конфига, чтобы
        // поддержать кросс-доменную схему (витрина и API на разных origin).
        $cookie = Cookie::make(
            'utm_link_id',
            (string) $link->id,
            (int) $cfg['cookie_minutes'],
            null,                              // path
            $cfg['cookie_domain'] ?: null,     // domain
            (bool) $cfg['cookie_secure'],      // secure
            true,                              // httpOnly
            false,                             // raw
            $cfg['cookie_same_site'] ?: null   // sameSite
        );

        return redirect()->away($link->target_url_with_params)->withCookie($cookie);
    }

    private function homeUrl(): string
    {
        return rtrim((string) config('utm.tracking_base_url', config('app.url')), '/').'/';
    }
}
