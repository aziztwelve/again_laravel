<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\SeoPage;
use App\Services\Catalog\SitemapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SeoController extends Controller
{
    /** GET /api/public/seo/page?path=/faq – заголовок и описание страницы; пустые поля заменяет шаблон витрины. */
    public function page(Request $request): JsonResponse
    {
        $validated = $request->validate(['path' => ['required', 'string', 'max:255']]);
        $page = SeoPage::where('path', $validated['path'])->first();

        return response()->json([
            'success' => true,
            'data' => [
                'seo_title' => $page?->seo_title,
                'seo_description' => $page?->seo_description,
            ],
        ]);
    }

    /** GET /api/public/seo/sitemap – адреса и даты для sitemap.xml. */
    public function sitemap(SitemapService $sitemap): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $sitemap->data()]);
    }
}
