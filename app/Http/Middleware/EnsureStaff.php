<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Пропускает только сотрудников. auth:sanctum принимает любой токен, в том числе покупателя
 * (App\Models\Client), поэтому одного входа для маршрутов админки недостаточно.
 */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user() instanceof User, 403, 'Доступ запрещён');

        return $next($request);
    }
}
