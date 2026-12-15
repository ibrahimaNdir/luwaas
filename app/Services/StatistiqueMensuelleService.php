<?php

namespace App\Services;

use App\Models\Bail;
use App\Models\Demande;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Propriete;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class StatistiqueMensuelleService
{
    /**
     * Return a closure that builds the base query for payments related to a proprietor.
     *
     * @return \Closure
     */
    private function basePaiements(int $ownerId)
    {
        return fn () => Paiement::whereHas(
            'bail.logement.propriete',
            fn ($q) => $q->where('proprietaire_id', $ownerId)
        );
    }

    /**
     * Compute statistics for a given proprietaire and date boundaries.
     *
     * @param  Carbon  $debut  inclusive start date
     * @param  Carbon  $fin  inclusive end date
     * @return array metric => value
     */
    public function compute(int $ownerId, Carbon $debut, Carbon $fin): array
    {
        $basePaiements = $this->basePaiements($ownerId);

        // Stats temps réel (but using given date boundaries)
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

        // Flux metrics using date boundaries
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
            ->sum('montant_restant'); // note: not date‑filtered per original service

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
            'nb_proprietes' => $totalProprietes,
            'nb_logements' => $statsLogements->total_logements ?? 0,
            'nb_logements_occupe' => $statsLogements->total_occupe ?? 0,
            'nb_logements_disponible' => $statsLogements->total_disponible ?? 0,
            'taux_occupation' => $tauxOccupation,
            'nb_baux_actifs' => $bailsActifs ?? 0,
            'demandes_en_attente' => $demandesEnAttente ?? 0,
            'revenus_recus' => $revenusRecus ?? 0,
            'paiements_attendus' => $paiementsAttendus ?? 0,
            'paiements_en_retard' => $paiementsEnRetard ?? 0,
            'taux_recouvrement' => $tauxRecouvrement ?? 0.0,
            'loyers_manuels' => $loyersManuelsDuMois ?? 0,
        ];
    }

    /**
     * Get historical monthly statistics for a proprietor.
     *
     * @param  string|null  $du  Start month in YYYY-MM format (inclusive, optional)
     * @param  string|null  $au  End month in YYYY-MM format (inclusive, optional)
     * @return array Monthly data with evolution data
     */
    public function historiqueMensuel(int $ownerId, ?string $du, ?string $au): array
    {
        // Determine date boundaries for the query
        $now = Carbon::now();

        // Set default boundaries: last 24 months, max 24 months as per spec
        $dateFin = $au ? Carbon::createFromFormat('Y-m', $au)->endOfMonth() : $now->copy()->endOfMonth();
        $dateDebut = $du ? Carbon::createFromFormat('Y-m', $du)->startOfDay() : $dateFin->copy()->subMonths(23)->startOfDay();

        // Get first payment date to limit historical data
        $firstPaymentDate = $this->getFirstPaymentDate($ownerId);
        if ($firstPaymentDate) {
            $dateDebut = $dateDebut->max($firstPaymentDate->startOfDay());
        }

        // Generate all months in range
        $months = [];
        $current = $dateDebut->copy()->startOfMonth();
        $end = $dateFin->copy()->endOfMonth();

        while ($current->lte($end)) {
            $months[] = $current->copy();
            $current->addMonth();
        }

        // Process each month
        $result = [];
        $previousMonthData = null;

        foreach ($months as $month) {
            $monthStart = $month->copy()->startOfDay();
            $monthEnd = $month->copy()->endOfDay();

            // Get stats for this month
            $monthStats = $this->compute($ownerId, $monthStart, $monthEnd);

            // Calculate evolution compared to previous month
            $evolution = $this->calculateEvolution($monthStats, $previousMonthData);

            $result[] = [
                'periode' => $month->format('Y-m'),
                'value' => $monthStats,
                'evolution' => $evolution,
            ];

            $previousMonthData = $monthStats;
        }

        return $result;
    }

    /**
     * Get the first payment date for a proprietor.
     */
    private function getFirstPaymentDate(int $ownerId): ?Carbon
    {
        $date = $this->basePaiements($ownerId)
            ->min('date_paiement');

        return $date ? Carbon::instance($date) : null;
    }

    /**
     * Calculate evolution metrics comparing current to previous month.
     *
     * @param  array  $current  Current month stats
     * @param  array|null  $previous  Previous month stats or null
     * @return array Evolution data
     */
    private function calculateEvolution(array $current, ?array $previous): array
    {
        if (! $previous) {
            // First month - no evolution data
            return [
                'hausse_absolue' => null,
                'hausse_pourcent' => null,
                'tendance' => 'nouveau',
                'sentiment' => 'neutre',
            ];
        }

        $evolution = [];
        $sentiment = 'neutre';

        // Define which metrics are "good" to increase
        $bonneHausse = [
            'nb_proprietes',
            'nb_logements',
            'nb_logements_occupe',
            'nb_logements_disponible',
            'nb_baux_actifs',
            'revenus_recus',
            'paiements_attendus',
            'loyers_manuels',
            'taux_occupation',
            'taux_recouvrement',
        ];

        $mauvaiseHausse = [
            'demandes_en_attente',
            'paiements_en_retard',
        ];

        foreach ($current as $key => $value) {
            if (! isset($previous[$key])) {
                $evolution[$key.'_hausse_absolue'] = null;
                $evolution[$key.'_hausse_pourcent'] = null;
                $evolution[$key.'_tendance'] = 'nouveau';
                $evolution[$key.'_sentiment'] = 'neutre';

                continue;
            }

            $diff = $value - $previous[$key];
            $pourcent = $previous[$key] != 0 ? round(($diff / $previous[$key]) * 2, 2) : null;

            // Determine tendance
            if ($diff > 0) {
                $tendance = 'hausse';
            } elseif ($diff < 0) {
                $tendance = 'baisse';
            } else {
                $tendance = 'stable';
            }

            // Determine sentiment based on whether increase is good or bad
            if (in_array($key, $bonneHausse)) {
                $sentiment = $diff > 0 ? 'positif' : ($diff < 0 ? 'negatif' : 'neutre');
            } elseif (in_array($key, $mauvaiseHausse)) {
                $sentiment = $diff > 0 ? 'negatif' : ($diff < 0 ? 'positif' : 'neutre');
            } else {
                $sentiment = 'neutre';
            }

            $evolution[$key.'_hausse_absolue'] = $diff;
            $evolution[$key.'_hausse_pourcent'] = $pourcent;
            $evolution[$key.'_tendance'] = $tendance;
            $evolution[$key.'_sentiment'] = $sentiment;
        }

        return $evolution;
    }
}
