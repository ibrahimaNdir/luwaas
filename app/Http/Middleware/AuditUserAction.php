<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuditUserAction
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // Only log for authenticated users (optional)
        if (Auth::check()) {
            ActivityLog::create([
                'description' => 'User accessed '.$request->path().' with '.$request->method(),
                'properties' => [
                    'route' => $request->path(),
                    'method' => $request->method(),
                    'ip' => $request->ip(),
                    'user_agent' => $request->header('User-Agent'),
                    'request_data' => $request->all(), // be careful with large payloads; you may filter
                    'response_status' => $response->getStatusCode(),
                ],
                'user_id' => Auth::id(),
            ]);
        }

        return $response;
    }
}
