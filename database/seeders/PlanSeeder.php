<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // PLAN STARTER (5 logements max - GRATUIT)
        Plan::create([
            'slug' => 'starter',
            'name' => 'Starter',
            'tier' => 'starter',
            'billing_cycle' => 'monthly',
            'price_xof' => 0, // Gratuit
            'publications_max' => 5,
            'is_active' => true,
            'features' => [
                'Gestion des propriétés',
                'Gestion des locataires',
                'Gestion des baux',
                'Paiement des loyers',
                'Tableau de bord basique',
            ],
        ]);

        // PLAN FREE (essai gratuit - pour tests de rétrogradation)
        Plan::create([
            'slug' => 'free',
            'name' => 'Free Trial',
            'tier' => 'free',
            'billing_cycle' => null,
            'price_xof' => 0,
            'publications_max' => 5, // ← même limite que Starter pour pouvoir publier
            'is_active' => true,
            'features' => [],
        ]);

        // PLAN PRO (15 logements max + fonctionnalités avancées - PAYANT)
        Plan::create([
            'slug' => 'pro-monthly',
            'name' => 'Pro',
            'tier' => 'pro',
            'billing_cycle' => 'monthly',
            'price_xof' => 10000, // 10,000 FCFA par mois (à ajuster selon vos besoins)
            'publications_max' => 15,
            'is_active' => true,
            'features' => [
                'Gestion des propriétés',
                'Gestion des locataires',
                'Gestion des baux',
                'Paiement des loyers',
                'Tableau de bord basique',
                'Mise en avant des logements',
                'Rapports financiers avancés',
                'Export Excel',
            ],
        ]);

        // PLAN PRO ANNUEL (même fonctionnalités que le mensuel, facturation annuelle)
        Plan::create([
            'slug' => 'pro-yearly',
            'name' => 'Pro Annuel',
            'tier' => 'pro',
            'billing_cycle' => 'yearly',
            'price_xof' => 100000, // 100,000 FCFA par an (équivalent à 10 mois)
            'publications_max' => 15,
            'is_active' => true,
            'features' => [
                'Gestion des propriétés',
                'Gestion des locataires',
                'Gestion des baux',
                'Paiement des loyers',
                'Tableau de bord basique',
                'Mise en avant des logements',
                'Rapports financiers avancés',
                'Export Excel',
            ],
        ]);
    }
}
