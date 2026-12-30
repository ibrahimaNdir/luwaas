<?php

namespace App\Providers;

use App\Contracts\PaymentGatewayInterface;
use App\Contracts\SmsProviderInterface;
use App\Services\Gateways\PaydunyaGateway;
use App\Services\Otp\EmailOtpService;
use App\Services\Otp\OtpServiceInterface;
use App\Services\Sms\FakeSmsDriver;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // OTP
        $this->app->bind(OtpServiceInterface::class, EmailOtpService::class);
        $this->app->singleton(SubscriptionService::class);

        // SMS
        $this->app->bind(SmsProviderInterface::class, FakeSmsDriver::class);

        // ──────────────────────────────────────────────────────────────
        // GATEWAY DE PAIEMENT
        // Pour changer d'agrégateur : remplacer PaydunyaGateway par
        // la nouvelle classe (ex: ByctorysGateway, CinetPayGateway).
        // UNE SEULE LIGNE à modifier. Aucun autre fichier ne change.
        // ──────────────────────────────────────────────────────────────
        $this->app->bind(PaymentGatewayInterface::class, PaydunyaGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Force HTTPS en production pour protéger les tokens Sanctum et les données en transit
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }
    }
}
