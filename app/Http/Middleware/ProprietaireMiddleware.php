<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProprietaireMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (auth()->check() && auth()->user()->user_type === 'proprietaire') {
            return $next($request);
        }

        return response()->json([
            'message' => 'Accès non autorisé. Réservé aux propriétaires.',
        ], 403);

    }
}
