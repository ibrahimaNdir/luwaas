<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Journal d'audit des actions utilisateur.
 *
 * - Ne loggue que les opérations d'écriture (POST, PUT, PATCH, DELETE)
 * - Filtre les données sensibles (mots de passe, OTP, tokens) du payload stocké
 * - Enregistre le sujet (type + id) pour traçabilité fine
 */
class AuditUserAction
{
    /**
     * Champs sensibles à exclure du journal d'audit.
     */
    protected array $sensitiveFields = [
        'password',
        'password_confirmation',
        'phone_otp',
        'otp',
        'otp_attempts',
        'token',
        'api_token',
        'remember_token',
        'access_token',
        'refresh_token',
    ];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // On n'audit que les utilisateurs authentifiés ET les opérations d'écriture
        if (! Auth::check() || ! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        $user = Auth::user();

        ActivityLog::create([
            'description' => ucfirst($request->method()).' '.$request->path().' par '.($user->email ?? $user->id),
            'properties' => [
                'route' => $request->path(),
                'method' => $request->method(),
                'ip' => $request->ip(),
                'user_agent' => $request->header('User-Agent'),
                'request_data' => $this->sanitize($request->all()),
                'response_status' => $response->getStatusCode(),
            ],
            'user_id' => $user->id,
            'subject_type' => $user::class,
            'subject_id' => $user->id,
        ]);

        return $response;
    }

    /**
     * Retire les champs sensibles du tableau de données avant stockage.
     */
    protected function sanitize(array $data): array
    {
        return array_filter(
            $data,
            fn ($key) => ! in_array(strtolower((string) $key), $this->sensitiveFields, true),
            ARRAY_FILTER_USE_KEY
        );
    }
}
