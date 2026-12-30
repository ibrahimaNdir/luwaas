<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TrackUserActivity
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($request->user()) {
            $userId = $request->user()->id;

            // Récupérer la liste actuelle des utilisateurs en ligne
            $online = Cache::get('online_user_ids', []);

            // Marquer l'utilisateur avec son dernier timestamp d'activité
            $online[$userId] = now()->timestamp;

            // Expiration : 5 minutes d'inactivité max
            Cache::put('online_user_ids', $online, now()->addMinutes(5));

            Log::debug("Utilisateur {$userId} marqué en ligne");
        }

        return $response;
    }
}
