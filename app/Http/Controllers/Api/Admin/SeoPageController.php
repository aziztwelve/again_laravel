<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SeoPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Админка: Настройки → SEO страниц. */
class SeoPageController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => SeoPage::query()->orderBy('id')
                ->get(['id', 'path', 'label', 'seo_title', 'seo_description', 'updated_at']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $page = SeoPage::create($request->validate([
            // Только адрес страницы: без домена, параметров и слеша на конце.
            'path' => ['required', 'string', 'max:255', 'regex:#^/([a-z0-9_-]+(/[a-z0-9_-]+)*)?$#', Rule::unique('seo_pages', 'path')],
            'label' => ['required', 'string', 'max:255'],
        ] + $this->textRules()));

        return response()->json(['success' => true, 'message' => 'Страница добавлена', 'data' => $page], 201);
    }

    public function update(Request $request, SeoPage $seoPage): JsonResponse
    {
        $seoPage->update($request->validate($this->textRules()));

        return response()->json(['success' => true, 'message' => 'SEO-тексты сохранены', 'data' => $seoPage]);
    }

    private function textRules(): array
    {
        return [
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
        ];
    }
}
