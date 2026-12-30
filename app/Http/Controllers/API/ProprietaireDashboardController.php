<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
// app/Http/Controllers/DashboardController.php

use App\Http\Resources\ProprietaireDashboardResource;
use App\Services\ProprietaireDashboardService;
use App\Services\StatistiqueMensuelleService;
use Illuminate\Http\Request;

class ProprietaireDashboardController extends Controller
{
    public function __construct(
        private ProprietaireDashboardService $dashboardService,
        private StatistiqueMensuelleService $statsService
    ) {}

    /**
     * GET /proprietaire/dashboard
     *
     * Le dashboard Starter affiche les stats de base.
     * Le dashboard Pro (payant) ajoute le bilan financier comparatif mensuel
     * et les indicateurs avancés.
     */
    public function proprietaire(Request $request)
    {
        $proprietaire = $request->user()->proprietaire;
        $proprietaireId = $proprietaire->id;

        // ✅ Données de base (communes à tous les propriétaires)
        $data = $this->dashboardService->dashboard($proprietaireId);

        // 💎 Données réservées aux abonnements payants (Pro / Enterprise)
        if ($proprietaire->plan !== 'starter') {
            $data['bilan_comparatif_mensuel'] = $this->dashboardService->bilanComparatifMensuel($proprietaireId);
            $data['features_pro'] = [
                'bilan_financier_comparatif' => true,
                'export_excel' => $proprietaire->canUseFeature('Export Excel'),
                'rapports_financiers_avances' => $proprietaire->canUseFeature('Rapports financiers avancés'),
                'mise_en_avant_logements' => $proprietaire->canUseFeature('Mise en avant des logements'),
            ];
        } else {
            $data['features_pro'] = [
                'bilan_financier_comparatif' => false,
                'export_excel' => false,
                'rapports_financiers_avances' => false,
                'mise_en_avant_logements' => false,
            ];
        }

        // ✅ Retourne via Resource
        return new ProprietaireDashboardResource($data);
    }

    /**
     * GET /proprietaire/stats/historique-6-mois
     * (Optionnel si tu veux séparer les endpoints)
     */
    public function historique6Mois(Request $request)
    {
        $proprietaireId = $request->user()->proprietaire->id;
        $data = $this->dashboardService->historique6Mois($proprietaireId);

        return response()->json($data);
    }

    /**
     * GET /proprietaire/stats/par-propriete
     */
    public function statsParPropriete(Request $request)
    {
        $proprietaireId = $request->user()->proprietaire->id;
        $data = $this->dashboardService->statsParPropriete($proprietaireId);

        return response()->json($data);
    }

    /**
     * GET /proprietaire/stats/historique-mensuel
     */
    public function historiqueMensuel(Request $request)
    {
        $proprietaireId = $request->user()->proprietaire->id;
        $du = $request->query('du');
        $au = $request->query('au');

        $data = $this->statsService->historiqueMensuel($proprietaireId, $du, $au);

        return response()->json($data);
    }

    /**
     * GET /proprietaire/stats/bilan-comparatif-mensuel
     *
     * Bilan financier comparatif mois par mois (upgrade / downgrade / stable).
     * Réservé aux abonnements payants (Pro / Enterprise) — bloqué pour le plan Starter gratuit.
     */
    public function bilanComparatifMensuel(Request $request)
    {
        $proprietaire = $request->user()->proprietaire;

        // 🔒 Verrou : réservé aux abonnements payants, pas le Starter gratuit
        if ($proprietaire->plan === 'starter') {
            return response()->json([
                'message' => 'Cette fonctionnalité nécessite un abonnement Pro ou Enterprise.',
                'code' => 'FEATURE_REQUIRES_PAID_PLAN',
            ], 403);
        }

        $proprietaireId = $proprietaire->id;
        $data = $this->dashboardService->bilanComparatifMensuel($proprietaireId);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
