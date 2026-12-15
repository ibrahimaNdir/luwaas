<?php

namespace Tests\Feature;

use App\Models\Bail;
use App\Models\Commune;
use App\Models\Departement;
use App\Models\Locataire;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Proprietaire;
use App\Models\Propriete;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Services\ScoreLocataireService;

class ScoreLocataireTest extends TestCase
{
    use RefreshDatabase;

    private function createLocataire()
    {
        $user = User::factory()->locataire()->create();
        return Locataire::create([
            'user_id' => $user->id,
            'locataire_id' => 'LOC-' . $user->id,
            'is_actif' => true,
            'score_fiabilite' => 100,
        ]);
    }

    private function createPaiement(Locataire $locataire, $dateEcheance)
    {
        // Create region, departement, commune for the property
        $region = Region::create([
            'nom' => 'Test Region',
            'code' => 'TR',
        ]);

        $departement = Departement::create([
            'nom' => 'Test Departement',
            'code' => 'TD01',
            'region_id' => $region->id,
        ]);

        $commune = Commune::create([
            'nom' => 'Test Commune',
            'code' => 'TC',
            'departement_id' => $departement->id,
        ]);

        // Create proprietor user and profile
        $propUser = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::create([
            'user_id' => $propUser->id,
            'proprietaire_id' => 'PROP-TEST-' . $propUser->id,
            'is_actif' => true,
        ]);

        // Create property
        $propriete = Propriete::create([
            'proprietaire_id' => $proprietaire->id,
            'region_id' => $region->id,
            'departement_id' => $departement->id,
            'commune_id' => $commune->id,
            'titre' => 'Test Property',
            'adresse' => '123 Test Street',
            'ville' => 'Dakar',
            'prix' => 1000000,
        ]);

        // Create logement
        $logement = Logement::create([
            'propriete_id' => $propriete->id,
            'numero' => '101',
            'typelogement' => 'appartement',
            'nombre_chambres' => 2,
            'nombre_salles_de_bain' => 1,
            'prix_loyer' => 50000,
            'statut_occupe' => 'disponible',
        ]);

        // Calculate caution values (1 month caution, no spread)
        $montantLoyer = 50000;
        $nombreMoisCaution = 1;
        $montantCautionTotal = $montantLoyer * $nombreMoisCaution;
        $montantCautionSignature = $montantLoyer; // 1 month
        $montantCautionEtale = 0;
        $mensualiteCaution = 0;
        $moisEtalementRestants = 0;

        // Create bail linking the logement and the locataire
        $bail = Bail::create([
            'logement_id' => $logement->id,
            'locataire_id' => $locataire->id,
            'proprietaire_id' => $proprietaire->id,
            'montant_loyer' => $montantLoyer,
            'nombre_mois_caution' => $nombreMoisCaution,
            'montant_caution_total' => $montantCautionTotal,
            'montant_caution_signature' => $montantCautionSignature,
            'montant_caution_etale' => $montantCautionEtale,
            'mensualite_caution' => $mensualiteCaution,
            'mois_etalement_restants' => $moisEtalementRestants,
            'date_debut' => now()->toDateString(),
            'date_fin' => now()->addYear()->toDateString(),
            'statut' => 'en_attente_paiement',
        ]);

        // Create paiement linked to the bail
        return Paiement::create([
            'locataire_id' => $locataire->id,
            'bail_id' => $bail->id,
            'type' => 'loyer_mensuel',
            'montant_attendu' => 1000,
            'statut' => 'impayé',
            'date_echeance' => $dateEcheance
        ]);
    }

    public function test_paiement_en_ligne_a_temps_augmente_score()
    {
        $locataire = $this->createLocataire();
        $paiement = $this->createPaiement($locataire, now()->addDays(5)->format('Y-m-d'));

        $service = new ScoreLocataireService();
        $service->mettreAJourScore($locataire, $paiement);

        $locataire->refresh();
        
        $this->assertEquals(100, $locataire->score_fiabilite); // Score remains at max (100) due to clamping
        $this->assertEquals(1, $locataire->total_paiements_en_ligne);
        $this->assertEquals(1, $locataire->total_paiements_a_temps);
        $this->assertEquals(0, $locataire->total_paiements_en_retard);
    }

    public function test_paiement_en_ligne_en_retard_diminue_score()
    {
        $locataire = $this->createLocataire();
        $paiement = $this->createPaiement($locataire, now()->subDays(5)->format('Y-m-d'));

        $service = new ScoreLocataireService();
        $service->mettreAJourScore($locataire, $paiement);

        $locataire->refresh();
        
        $this->assertEquals(90, $locataire->score_fiabilite); // 100 - 10
        $this->assertEquals(1, $locataire->total_paiements_en_ligne);
        $this->assertEquals(0, $locataire->total_paiements_a_temps);
        $this->assertEquals(1, $locataire->total_paiements_en_retard);
    }

    public function test_locataire_peut_voir_son_propre_score()
    {
        $this->markTestSkipped('Fonctionnalité score en stand-by');

        $locataire = $this->createLocataire();
        $locataire->update(['score_fiabilite' => 100]);

        $response = $this->actingAs($locataire->user)->getJson('/api/locataire/mon-score');

        $response->assertStatus(200)
                 ->assertJsonPath('score', 100);
    }
}
