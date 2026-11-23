<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

readonly class EnsureRoomsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('features.rooms'), 404);

        return $next($request);
    }
}
