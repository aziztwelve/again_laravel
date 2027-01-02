<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Services\Traffic\TrafficVisitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/** Витрина сообщает о новом визите: откуда пришёл посетитель и с какими метками. */
class TrafficVisitController extends Controller
{
    public function store(Request $request, TrafficVisitService $visits): JsonResponse
    {
        $data = $request->validate([
            'referrer' => 'nullable|string|max:4096',
            'utm_source' => 'nullable|string|max:1000',
            'utm_medium' => 'nullable|string|max:1000',
            'utm_campaign' => 'nullable|string|max:1000',
            'utm_content' => 'nullable|string|max:1000',
            'utm_term' => 'nullable|string|max:1000',
            'click' => 'nullable|in:yclid,gclid',
        ]);

        $visitorId = $request->cookie(TrafficVisitService::COOKIE);
        if (! $visits->isVisitorId($visitorId)) {
            $visitorId = bin2hex(random_bytes(16));
        }

        if (! $visits->record($visitorId, $data, $request->userAgent())) {
            return response()->json(['success' => true]);
        }

        $config = config('utm.attribution');

        return response()->json(['success' => true])->withCookie(Cookie::make(
            TrafficVisitService::COOKIE,
            $visitorId,
            (int) $config['cookie_minutes'],
            null,
            $config['cookie_domain'] ?: null,
            $request->isSecure() || (bool) $config['cookie_secure'],
            true,
            false,
            $config['cookie_same_site'] ?: null,
        ));
    }
}
