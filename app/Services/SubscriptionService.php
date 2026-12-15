<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Proprietaire;

class SubscriptionService
{
    protected SystemConfigService $configService;

    public function __construct(SystemConfigService $configService)
    {
        $this->configService = $configService;
    }

    /**
     * Calcule le prix dynamique d'un abonnement selon le modèle économique.
     */
    public function calculatePrice(Proprietaire $proprietaire, Plan $plan): float
    {
        // Si un prix forfaitaire est défini, l'utiliser directement
        if ($plan->price_xof !== null) {
            return (float) $plan->price_xof;
        }

        // Sinon, calculer basé sur le prix de base et le nombre de biens
        $nbBiens = $proprietaire->logements()
            ->where('statut_publication', 'publie')
            ->where('statut_occupe', 'disponible')
            ->count();

        return ($plan->price_base_xof ?? 0) + ($nbBiens * ($plan->price_per_property_xof ?? 0));
    }
}
