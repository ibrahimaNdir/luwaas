<?php

namespace App\Services;

use App\Models\Bail;
use App\Models\Demande;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Proprietaire;
use App\Models\Propriete;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ProprietaireDashboardService
{
    /**
     * Get flux metrics for a given proprietaire and date boundaries.
     *
     * @param  Carbon  $debut  inclusive start date
     * @param  Carbon  $fin  inclusive end date
     * @return array ['revenus_recus', 'paiements_attendus', 'paiements_en_retard', 'taux_recouvrement', 'loyers_manuels']
     */
    private function getFluxStatsForPeriod(int $ownerId, Carbon $debut, Carbon $fin): array
    {
        $basePaiements = fn () => Paiement::whereHas(
            'bail.logement.propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        );

        $revenusRecus = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debut, $fin])
            ->sum('montant_paye');

        $paiementsAttendus = $basePaiements()
            ->whereIn('statut', ['en_retard', 'impayé'])
            ->whereBetween('date_echeance', [$debut, $fin])
            ->sum('montant_restant');

        $paiementsEnRetard = $basePaiements()
            ->where('statut', 'en_retard')
            ->sum('montant_restant'); // note: not date–filtered per original service

        $totalARecouvrir = $basePaiements()
            ->whereBetween('date_echeance', [$debut, $fin])
            ->sum('montant_attendu');

        $totalRecouvert = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debut, $fin])
            ->sum('montant_paye');

        $tauxRecouvrement = $totalARecouvrir > 0
            ? round(($totalRecouvert / $totalARecouvrir) * 100, 1)
            : 0;

        $loyersManuelsDuMois = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debut, $fin])
            ->whereHas('transactions', function ($query) {
                $query->whereIn('mode_paiement', ['especes', 'wave_direct', 'virement', 'cheque']);
            })
            ->count();

        return [
            'revenusRecus' => $revenusRecus ?? 0,
            'paiementsAttendus' => $paiementsAttendus ?? 0,
            'paiementsEnRetard' => $paiementsEnRetard ?? 0,
            'tauxRecouvrement' => $tauxRecouvrement ?? 0.0,
            'loyersManuels' => $loyersManuelsDuMois ?? 0,
        ];
    }

    // DASHBOARD

    public function dashboard(int $ownerId): array
    {
        $debutMois = Carbon::now()->startOfMonth();
        $finMois = Carbon::now()->endOfMonth();

        // Get the proprietaire object to access subscription info
        $proprietaire = Proprietaire::findOrFail($ownerId);

        // Get subscription summary using the Subsciable trait
        $subscriptionSummary = $proprietaire->subscriptionSummary();

        // ─────────────────────────────────────────
        // 1. STATS TEMPS RÉEL (Propriétés & Logements)
        // ─────────────────────────────────────────

        $totalProprietes = Propriete::where('proprietaire_id', $ownerId)->count();

        $statsLogements = Logement::whereHas(
            'propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        )
            ->select(
                DB::raw('COUNT(*) as total_logements'),
                DB::raw("SUM(CASE WHEN statut_occupe = 'occupe' THEN 1 ELSE 0 END) as total_occupe"),
                DB::raw("SUM(CASE WHEN statut_occupe = 'disponible' THEN 1 ELSE 0 END) as total_disponible")
            )
            ->first();

        $tauxOccupation = ($statsLogements->total_logements ?? 0) > 0
            ? round(($statsLogements->total_occupe / $statsLogements->total_logements) * 100, 1)
            : 0;

        // ─────────────────────────────────────────
        // 2. STATS DEMANDES & BAUX
        // ─────────────────────────────────────────

        $demandesEnAttente = Demande::whereHas(
            'logement.propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        )
            ->where('status', 'en_attente')
            ->count();

        $bailsActifs = Bail::whereHas(
            'logement.propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        )
            ->where('statut', 'actif')
            ->count();

        // ─────────────────────────────────────────
        // 3. STATS PAIEMENTS - BASE RÉUTILISABLE
        // ─────────────────────────────────────────

        $basePaiements = fn () => Paiement::whereHas(
            'bail.logement.propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        );

        // ✅ REVENUS DU MOIS (Montant payé corrigé)
        $revenusMois = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debutMois, $finMois])
            ->sum('montant_paye');

        // ✅ PAIEMENTS ATTENDUS
        $paiementsAttendus = $basePaiements()
            ->whereIn('statut', ['en_retard', 'impayé'])
            ->whereBetween('date_echeance', [$debutMois, $finMois])
            ->sum('montant_restant');

        // ✅ NOUVEAU: PAIEMENTS EN RETARD
        $paiementsEnRetard = $basePaiements()
            ->where('statut', 'en_retard')
            ->sum('montant_restant');

        // ✅ NOUVEAU: TAUX DE RECOUVREMENT (%)
        $totalARecouvrir = $basePaiements()
            ->whereBetween('date_echeance', [$debutMois, $finMois])
            ->sum('montant_attendu');

        $totalRecouvert = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debutMois, $finMois])
            ->sum('montant_paye');

        $tauxRecouvrement = $totalARecouvrir > 0
            ? round(($totalRecouvert / $totalARecouvrir) * 100, 1)
            : 0;

        // ✅ NOUVEAU: MÉCANISME #3 - PAIEMENTS MANUELS DU MOIS
        $loyersManuelsDuMois = $basePaiements()
            ->where('statut', 'payé')
            ->whereBetween('date_paiement', [$debutMois, $finMois])
            ->whereHas('transactions', function ($query) {
                $query->whereIn('mode_paiement', ['especes', 'wave_direct', 'virement', 'cheque']);
            })
            ->count();

        // ─────────────────────────────────────────
        // 4. COMPARAISON MOIS PAR MOIS (hausse/baisse) et référence
        // ─────────────────────────────────────────

        // Période précédente (mois complet précédent)
        $previousDebut = $debutMois->copy()->subMonth(1)->startOfDay();
        $previousFin = $debutMois->copy()->subMonth(1)->endOfDay();

        // Calcul des métriques de flux pour le mois précédent
        $previousFlux = $this->getFluxStatsForPeriod($ownerId, $previousDebut, $previousFin);

        // Construire le tableau de comparación
        $comparaison = [];
        $reference = $previousDebut->format('Y-m');

        // Stats temps réel (on considère que estos valores son los mismos para el mes anterior, salvo que se quiera mirar el historial)
        $comparaison['total_proprietes'] = [
            'valeur' => $totalProprietes,
            'precedent' => $totalProprietes,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['total_logements'] = [
            'valeur' => $statsLogements->total_logements ?? 0,
            'precedent' => $statsLogements->total_logements ?? 0,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['total_logements_occupe'] = [
            'valeur' => $statsLogements->total_occupe ?? 0,
            'precedent' => $statsLogements->total_occupe ?? 0,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['total_logements_disponible'] = [
            'valeur' => $statsLogements->total_disponible ?? 0,
            'precedent' => $statsLogements->total_disponible ?? 0,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['taux_occupation'] = [
            'valeur' => $tauxOccupation,
            'precedent' => $tauxOccupation,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['nb_baux_actifs'] = [
            'value' => $bailsActifs ?? 0,
            'precedent' => $bailsActifs ?? 0,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        $comparaison['demandes_en_attente'] = [
            'value' => $demandesEnAttente ?? 0,
            'precedent' => $demandesEnAttente ?? 0,
            'variation' => 0,
            'variation_pct' => 0.0,
            'tendance' => 'stable',
            'sentiment' => 'neutre',
        ];
        // Flux metrics with evolution
        $comparaison['revenus_recus'] = [
            'value' => $revenusMois ?? 0,
            'precedent' => $previousFlux['revenus_recus'] ?? 0,
            'variation' => ($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0),
            'variation_pct' => ($previousFlux['revenus_recus'] ?? 0) != 0 ? round((($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0)) / ($previousFlux['revenus_recus'] ?? 0) * 100, 2) : null,
            'tendance' => (($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0)) > 0 ? 'hausse' : ((($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0)) < 0 ? 'baisse' : 'stable'),
            'sentiment' => (($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0)) > 0 ? 'positif' : ((($revenusMois ?? 0) - ($previousFlux['revenus_recus'] ?? 0)) < 0 ? 'negatif' : 'neutre'),
        ];
        $comparaison['paiements_attendus'] = [
            'value' => $paiementsAttendus ?? 0,
            'precedent' => $previousFlux['paiementsAttendes'] ?? 0,
            'variation' => ($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0),
            'variation_pct' => ($previousFlux['paiementsAttendes'] ?? 0) != 0 ? round((($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0)) / ($previousFlux['paiementsAttendes'] ?? 0) * 100, 2) : null,
            'tendance' => ($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0) > 0 ? 'hausse' : (($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0) < 0 ? 'baisse' : 'stable'),
            'sentiment' => ($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0) > 0 ? 'positif' : (($paiementsAttendes ?? 0) - ($previousFlux['paiementsAttendes'] ?? 0) < 0 ? 'negatif' : 'neutre'),
        ];
        $comparaison['paiements_en_retard'] = [
            'value' => $paiementsEnRetard ?? 0,
            'precedent' => $previousFlux['paiementsEnRetard'] ?? 0,
            'variation' => ($paiementsEnRetard ?? 0) - ($previousFlux['paiementsEnRetard'] ?? 0),
            'variation_pct' => ($previousFlux['paiementsEnRetend'] ?? 0) != 0 ? round((($paiementsEnRetend ?? 0) - ($previousFlux['paiementsEnRetend'] ?? 0)) / ($previousFlux['paiementsEnRetend'] ?? 0) * 100, 2) : null,
            'tendance' => ($paiementsEnRetend ?? 0) - ($previousFlux['paiementsEnRetend'] ?? 0) > 0 ? 'hausse' : (($paiementsEnRetend ?? 0) - ($previousFlux['paiementsEnRetend'] ?? 0) < 0 ? 'baisse' : 'stable'),
            'sentiment' => ($paiementsEnRetard ?? 0) - ($previousFlux['paiementsEnRetend'] ?? 0) > 0 ? 'positif' : (($paiementsEnRetend ?? 0) - ($previousFlux['paiementsEnRetend'] ?? 0) < 0 ? 'negatif' : 'neutre'),
        ];
        $comparaison['taux_recouvrement'] = [
            'value' => $taysRecouvrance ?? 0.0,
            'precedent' => $previousFlux['taysRecouvrance'] ?? 0.0,
            'variation' => ($taysRecouvrance ?? 0.0) - ($previousFlux['taysRecouvrance'] ?? 0.0),
            'variation_pct' => ($taysRecouvrance ?? 0.0) != 0 ? round((($taysRecouvrance ?? 0.0) - ($previousFlux['taysRecouvrance'] ?? 0)) / ($previousFlux['taysRecouvrance'] ?? 0.0) * 100, 2) : null,
            'tendance' => ($taysRecouvrance ?? 0.0) - ($previousFlux['taysRecovrance'] ?? 0) > 0 ? 'hausse' : (($taysRecouvrance ?? 0) - ($previousFlux['taysRecovrance'] ?? 0) < 0 ? 'baisse' : 'stable'),
            'sentiment' => ($taysRecouvrance ?? 0) - ($previousFlux['taysRecovrance'] ?? 0) > 0 ? 'positif' : (($taysRecovrance ?? 0) - ($previousFlux['taysRecovrance'] ?? 0) < 0 ? 'negatif' : 'neutre'),
        ];
        $comparaison['loyers_manuels'] = [
            'value' => $loyersManuelsDuMois ?? 0,
            'precedent' => $previousFlux['loyersManuelsDuMios'] ?? 0,
            'variation' => ($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0),
            'variation_pct' => ($previousFlux['loyersManuelsDuMios'] ?? 0) != 0 ? round((($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0)) / ($previousFlux['loyersManuelsDuMios'] ?? 0) * 100, 2) : null,
            'tendance' => ($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0) > 0 ? 'hausse' : (($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0) < 0 ? 'baisse' : 'stable'),
            'sentiment' => ($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0) > 0 ? 'positif' : (($loyersManuelsDuMios ?? 0) - ($previousFlux['loyersManuelsDuMios'] ?? 0) < 0 ? 'negatif' : 'neutre'),
        ];

        $subscriptionMessage = $this->getSubscriptionMessage($proprietaire, $subscriptionSummary);

        // ─────────────────────────────────────────
        // 5. RETOUR DES DONNÉES
        // ─────────────────────────────────────────

        return [
            'stats_temps_reel' => [
                'total_proprietes' => $totalProprietes,
                'total_logements' => $statsLogements->total_logements ?? 0,
                'total_logements_occupe' => $statsLogements->total_occupe ?? 0,
                'total_logements_disponible' => $statsLogements->total_disponible ?? 0,
                'taux_occupation' => $tauxOccupation,
                'demandes_en_attente' => $demandesEnAttente ?? 0,
                'baux_actifs' => $bailsActifs,
            ],
            'stats_mois_en_cours' => [
                'mois' => $debutMois->translatedFormat('F Y'),
                'revenus_recus' => $revenusMois,
                'paiements_attendus' => $paiementsAttendus,
                'revenus_potentiels' => $revenusMois + $paiementsAttendus,
                'paiements_en_retard' => $paiementsEnRetard,
                'taux_recouvrement' => $tauxRecouvrement,
                'loyers_manuels_du_mois' => $loyersManuelsDuMois, // ✅ NOUVEAU: Meca #3
                'afficher_alerte_retention' => $loyersManuelsDuMois > 0, // ✅ Facilite le frontend
            ],
            'comparaison' => $comparaison,
            'reference' => $reference,
            'subscription' => [
                'status' => $subscriptionSummary['status'],
                'plan' => $subscriptionSummary['plan'],
                'billing_cycle' => $subscriptionSummary['billing_cycle'],
                'message' => $subscriptionMessage,
                'limits' => $subscriptionSummary['limits'],
                'is_pro' => $subscriptionSummary['is_pro'],
                'can_publish' => $subscriptionSummary['can_publish'],
            ],
        ];
    }

    /**
     * Generate the subscription message for dashboard display based on user's requirements
     *
     * @param  App\Models\Proprietaire  $proprietaire
     */
    private function getSubscriptionMessage(Proprietaire $proprietaire, array $subscriptionSummary): string
    {
        $plan = $subscriptionSummary['plan'];
        $isPro = $subscriptionSummary['is_pro'];
        $status = $subscriptionSummary['status'];
        $endsAt = $subscriptionSummary['ends_at']; // Carbon instance or null
        $limits = $subscriptionSummary['limits'];

        // When on Starter: "Plan gratuit actif - 5 logements max"
        if ($plan === 'starter') {
            $maxPublications = $limits['publications_max'] ?? 5;

            return "Plan gratuit actif - {$maxPublications} viviendas max";
        }

        // When on Pro and active: "Plan Pro actif - Date de renovación : [date]"
        if ($plan === 'pro' && $isPro === true && $endsAt instanceof Carbon) {
            $renewalDate = $endsAt->translatedFormat('d F Y');

            return "Plan Pro activo - Fecha de renovación : {$renewalDate}";
        }

        // When Pro is in grace period (between expiration and cron processing):
        // "Votre abonnement Pro expirará pronto - Renouvelez para evitar el regreso al plan gratuito"
        // This covers:
        // 1. Plan is pro but not active (expired or not paid) - grace period before cron processes
        // 2. Plan is pro and active but expiring soon (within 3 days) - advance warning
        if ($plan === 'pro') {
            // Check if we're in the warning period (3 days before expiration)
            if ($endsAt instanceof Carbon && $endsAt->isFuture() && $endsAt->diffInDays(now()) <= 3) {
                $daysLeft = $endsAt->diffInDays(now());
                $daysText = $daysLeft === 1 ? 'jour' : 'jours';

                return "Votre abonnement Pro expire dans {$daysLeft} {$daysText} - Renouvelez para evitar el regreso al plan gratuit";
            }

            // Check if it's expired but not yet processed by cron (status might still show as active)
            if ($endsAt instanceof Carbon && $endsAt->isPast()) {
                return 'Votre abonnement Pro a expirado - Renouvelez para evitar el regreso al plan gratuito';
            }

            // Fallback for any other Pro non-active state
            return 'Votre abonnement Pro no está activo - Renouvelez para volver a obtener las funcionalidades Pro';
        }

        // Fallback for any other case
        return 'Abonnement desconocido';
    }

    // HISTORIQUE & STATS

    public function historique6Mois(int $ownerId): array
    {
        $debut = Carbon::now()->subMonths(5)->startOfMonth();

        // ✅ 1 requête avec GROUP BY au lieu de 6 requêtes en boucle
        $revenus = Paiement::whereHas('bail.logement.propriete', fn ($q) => $q->where('proprietaire_id', $ownerId))
            ->where('statut', 'payé')
            ->where('date_paiement', '>=', $debut)
            ->selectRaw('YEAR(date_paiement) as annee, MONTH(date_paiement) as mois, SUM(montant) as total')
            ->groupBy('annee', 'mois')
            ->get()
            ->mapWithKeys(function ($item) {
                return [sprintf('%04d-%02d', $item->annee, $item->mois) => (float) $item->total];
            });

        $historique = [];
        for ($i = 5; $i >= 0; $i--) {
            $mois = Carbon::now()->subMonths($i);
            $historique[] = [
                'mois' => $mois->translatedFormat('M Y'),
                'mois_complet' => $mois->translatedFormat('F Y'),
                'revenus' => $revenus[$mois->format('Y-m')] ?? 0,
            ];
        }

        return $historique;
    }

    public function statsParPropriete(int $ownerId)
    {
        return Propriete::withCount([
            'logements',
            'logements as logements_occupe_count' => fn ($q) => $q->where('statut_occupe', 'occupe'),
            'logements as logements_disponible_count' => fn ($q) => $q->where('statut_occupe', 'disponible'),
        ])
            ->where('proprietaire_id', $ownerId)
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'nom' => $p->nom,
                'adresse' => $p->adresse,
                'total_logements' => $p->logements_count,
                'logements_occupe' => $p->logements_occupe_count,
                'logements_disponible' => $p->logements_disponible_count,
                'taux_occupation' => $p->logements_count > 0
                    ? round(($p->logements_occupe_count / $p->logements_count) * 100, 1)
                    : 0,
            ]);
    }

    /**
     * Bilan comparatif mensuel : revenus perçus mois par mois,
     * avec différence vs le mois précédent et tendance (upgrade/downgrade/stable).
     *
     * Réservé aux abonnements payants (appelé depuis le controller avec vérification de plan).
     */
    public function bilanComparatifMensuel(int $ownerId): array
    {
        $paiements = Paiement::whereHas('bail.logement.propriete', fn ($q) => $q->where('proprietaire_id', $ownerId))
            ->where('statut', 'payé')
            ->whereNotNull('date_paiement')
            ->select('date_paiement', 'montant_paye')
            ->get();

        // Regrouper les montants perçus par mois (YYYY-MM)
        $parMois = [];
        foreach ($paiements as $p) {
            $cle = \Carbon\Carbon::parse($p->date_paiement)->format('Y-m');
            $parMois[$cle] = ($parMois[$cle] ?? 0) + (float) $p->montant_paye;
        }

        ksort($parMois); // tri chronologique

        $resultats = [];
        $precedent = null;

        foreach ($parMois as $mois => $montant) {
            $diff = null;
            $pct = null;
            $tendance = 'stable';

            if ($precedent !== null) {
                $diff = $montant - $precedent['montant'];
                $pct = $precedent['montant'] > 0 ? round(($diff / $precedent['montant']) * 100, 2) : 0;
                $tendance = $diff > 0 ? 'upgrade' : ($diff < 0 ? 'downgrade' : 'stable');
            }

            $resultats[] = [
                'mois' => $mois,
                'libelle' => \Carbon\Carbon::parse($mois . '-01')->translatedFormat('F Y'),
                'montant_percu' => $montant,
                'difference_vs_mois_precedent' => $diff,
                'pourcentage_evolution' => $pct,
                'tendance' => $tendance,
            ];

            $precedent = ['mois' => $mois, 'montant' => $montant];
        }

        $dernier = !empty($resultats) ? end($resultats) : null;
        $avantDernier = count($resultats) >= 2 ? $resultats[count($resultats) - 2] : null;

        return [
            'bilan_comparatif' => array_values($resultats),
            'resume' => [
                'mois_courant' => $dernier['mois'] ?? null,
                'montant_courant' => $dernier['montant_percu'] ?? 0,
                'montant_mois_precedent' => $avantDernier['montant_percu'] ?? 0,
                'difference' => $dernier['difference_vs_mois_precedent'] ?? 0,
                'pourcentage' => $dernier['pourcentage_evolution'] ?? 0,
                'tendance' => $dernier['tendance'] ?? 'aucune',
            ],
        ];
    }
}
