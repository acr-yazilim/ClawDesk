<?php

namespace App\Http\Middleware;

use App\Services\PromptJobs\PromptJobService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * İstem işi bayrağı (ISTEM_ISLERI; docs/ISTEM-ISI.md): kapalıyken /api/istem uçları kimlik denetiminden ÖNCE 404 döner.
 * Böylece bayrak kapalıyken uç anahtarlı ya da anahtarsız her istekte yokmuş gibi davranır.
 */
class IstemIsleriAcik
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PromptJobService::enabled(), 404);

        return $next($request);
    }
}
