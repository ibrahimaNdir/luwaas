<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ajoute les headers de sécurité HTTP sur chaque réponse API.
 * À activer en priorité sur le groupe 'api'.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Empêche le MIME-sniffing par le navigateur
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Empêche le clickjacking (iframe)
        $response->headers->set('X-Frame-Options', 'DENY');

        // Filtre XSS basique (navigateurs anciens)
        $response->headers->set('X-XSS-Protection', '1; mode=block');

        // Politique de référent stricte
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Content Security Policy restrictive pour une API (pas de contenu mixte)
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none';");

        // HSTS : forcer le navigateur à n'utiliser que HTTPS pendant 1 an
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        // Permissions policy : désactive les fonctionnalités navigateur inutiles
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=(), payment=(), usb=()');

        return $response;
    }
}
