<?php

namespace Tests\Feature;

use App\Models\Bail;
use App\Models\Locataire;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Plan;
use App\Models\Proprietaire;
use App\Models\Propriete;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.paydunya.master_key' => 'test-master-key']);
    }

    private function getValidHeaders(): array
    {
        return [
            'PAYDUNYA-MASTER-KEY' => hash('sha512', 'test-master-key')
        ];
    }

    /** @test */
    public function le_webhook_rejette_une_signature_invalide(): void
    {
        $response = $this->withHeaders([
            'PAYDUNYA-MASTER-KEY' => 'invalid-hash'
        ])->postJson('/api/webhook/paydunya', [
            'data' => [
                'status' => 'completed',
                'invoice' => ['token' => 'fake-token']
            ]
        ]);

        $response->assertStatus(403)
                 ->assertJson(['error' => 'Invalid signature']);
    }

    /** @test */
    public function le_webhook_valide_un_paiement_abonnement(): void
    {
        $user = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::create([
            'user_id' => $user->id,
            'proprietaire_id' => 'PROP-WH1',
            'subscription_status' => 'expired',
            'is_actif' => true,
        ]);

        $plan = Plan::create([
            'slug' => 'pro-monthly',
            'name' => 'Pro',
            'tier' => 'pro',
            'billing_cycle' => 'monthly',
            'price_xof' => 5000,
            'is_active' => true,
        ]);

        $subscription = Subscription::create([
            'proprietaire_id' => $proprietaire->id,
            'plan_id' => $plan->id,
            'status' => 'pending',
            'amount' => 5000,
            'payment_gateway' => 'paydunya',
            'paydunya_token' => 'sub-token-123',
        ]);

        $transaction = Transaction::create([
            'user_id' => $user->id,
            'subscription_id' => $subscription->id,
            'type' => 'subscription_payment',
            'montant' => 5000,
            'statut' => 'en_attente',
            'gateway_token' => 'sub-token-123',
            'payment_gateway' => 'paydunya',
            'mode_paiement' => 'wave',
        ]);

        $response = $this->withHeaders($this->getValidHeaders())
                         ->postJson('/api/webhook/paydunya', [
                             'data' => [
                                 'status' => 'completed',
                                 'transaction_id' => 'TXN-999',
                                 'invoice' => [
                                     'token' => 'sub-token-123',
                                     'total_amount' => 5000
                                 ]
                             ]
                         ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'statut' => 'valide',
        ]);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('proprietaires', [
            'id' => $proprietaire->id,
            'subscription_status' => 'active',
            'plan' => 'pro',
        ]);
    }

    /** @test */
    public function le_webhook_valide_un_paiement_loyer(): void
    {
        Event::fake([\App\Events\BailSigne::class]);

        $user = User::factory()->locataire()->create();
        $locataire = Locataire::create([
            'user_id' => $user->id,
            'locataire_id' => 'LOC-WH1',
        ]);

        $propUser = User::factory()->proprietaire()->create([
            'telephone' => '0601020304',
        ]);
        $proprietaire = Proprietaire::create([
            'user_id' => $propUser->id,
            'proprietaire_id' => 'PROP-WH2',
        ]);

        $region  = \App\Models\Region::create(['nom' => 'Dakar', 'code' => 'DK']);
        $dept    = \App\Models\Departement::create(['nom' => 'Dakar', 'code' => 'DK01', 'region_id' => $region->id]);
        $commune = \App\Models\Commune::create(['nom' => 'Plateau', 'code' => 'PLT', 'departement_id' => $dept->id]);

        $propriete = Propriete::create([
            'proprietaire_id' => $proprietaire->id,
            'titre' => 'Immeuble WH',
            'type' => 'immeuble',
            'region_id' => $region->id,
            'departement_id' => $dept->id,
            'commune_id' => $commune->id,
        ]);

        $logement = Logement::create([
            'propriete_id'          => $propriete->id,
            'numero'                => 'WH1',
            'typelogement'          => 'appartement',
            'nombre_chambres'       => 2,
            'nombre_salles_de_bain' => 1,
            'prix_loyer'            => 150000,
            'statut_occupe'         => 'disponible',
        ]);

        $bail = Bail::create([
            'logement_id'               => $logement->id,
            'locataire_id'              => $locataire->id,
            'proprietaire_id'           => $proprietaire->id,
            'montant_loyer'             => 150000,
            'nombre_mois_caution'       => 2,
            'montant_caution_total'     => 300000,
            'montant_caution_signature' => 300000,
            'jour_echeance'             => 5,
            'date_debut'                => now()->toDateString(),
            'date_fin'                  => now()->addYear()->toDateString(),
            'statut'                    => 'en_attente_paiement',
        ]);

        $paiement = Paiement::create([
            'bail_id' => $bail->id,
            'locataire_id' => $locataire->id,
            'type' => 'signature',
            'montant_attendu' => 300000,
            'montant_paye' => 0,
            'montant_restant' => 300000,
            'statut' => 'impayé',
            'date_echeance' => now()->toDateString(),
        ]);

        $transaction = Transaction::create([
            'user_id' => $user->id,
            'paiement_id' => $paiement->id,
            'type' => 'rent_payment',
            'montant' => 300000,
            'statut' => 'en_attente',
            'gateway_token' => 'rent-token-123',
            'payment_gateway' => 'paydunya',
            'mode_paiement' => 'wave',
        ]);

        $this->mock(\App\Services\BailService::class, function ($mock) {
            $mock->shouldReceive('genererLoyersMensuels')->once();
            $mock->shouldReceive('genererEtStockerPdf')->once();
        });

        $response = $this->withHeaders($this->getValidHeaders())
                         ->postJson('/api/webhook/paydunya', [
                             'data' => [
                                 'status' => 'completed',
                                 'transaction_id' => 'TXN-888',
                                 'invoice' => [
                                     'token' => 'rent-token-123',
                                     'total_amount' => 300000
                                 ]
                             ]
                         ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'statut' => 'valide',
        ]);

        $this->assertDatabaseHas('paiements', [
            'id' => $paiement->id,
            'statut' => 'payé',
            'montant_paye' => 300000,
        ]);

        $this->assertDatabaseHas('baux', [
            'id' => $bail->id,
            'statut' => 'actif',
        ]);

        $this->assertDatabaseHas('logements', [
            'id' => $logement->id,
            'statut_occupe' => 'occupe',
        ]);

        Event::assertDispatched(\App\Events\BailSigne::class);
    }

    /** @test */
    public function le_webhook_ne_traite_pas_deux_fois_le_meme_paiement(): void
    {
        Event::fake([\App\Events\BailSigne::class]);

        $user = User::factory()->locataire()->create();
        $locataire = Locataire::create([
            'user_id' => $user->id,
            'locataire_id' => 'LOC-WH-IDEMPOTENT',
        ]);

        $propUser = User::factory()->proprietaire()->create([
            'telephone' => '0601020304',
        ]);
        $proprietaire = Proprietaire::create([
            'user_id' => $propUser->id,
            'proprietaire_id' => 'PROP-WH-IDEMPOTENT',
        ]);

        $region  = \App\Models\Region::create(['nom' => 'Dakar', 'code' => 'DK']);
        $dept    = \App\Models\Departement::create(['nom' => 'Dakar', 'code' => 'DK01', 'region_id' => $region->id]);
        $commune = \App\Models\Commune::create(['nom' => 'Plateau', 'code' => 'PLT', 'departement_id' => $dept->id]);

        $propriete = Propriete::create([
            'proprietaire_id' => $proprietaire->id,
            'titre' => 'Immeuble WH',
            'type' => 'immeuble',
            'region_id' => $region->id,
            'departement_id' => $dept->id,
            'commune_id' => $commune->id,
        ]);

        $logement = Logement::create([
            'propriete_id'          => $propriete->id,
            'numero'                => 'WH-IDEM',
            'typelogement'          => 'appartement',
            'nombre_chambres'       => 2,
            'nombre_salles_de_bain' => 1,
            'prix_loyer'            => 150000,
            'statut_occupe'         => 'disponible',
        ]);

        $bail = Bail::create([
            'logement_id'               => $logement->id,
            'locataire_id'              => $locataire->id,
            'proprietaire_id'           => $proprietaire->id,
            'montant_loyer'             => 150000,
            'nombre_mois_caution'       => 2,
            'montant_caution_total'     => 300000,
            'montant_caution_signature' => 300000,
            'jour_echeance'             => 5,
            'date_debut'                => now()->toDateString(),
            'date_fin'                  => now()->addYear()->toDateString(),
            'statut'                    => 'en_attente_paiement',
        ]);

        $paiement = Paiement::create([
            'bail_id' => $bail->id,
            'locataire_id' => $locataire->id,
            'type' => 'signature',
            'montant_attendu' => 300000,
            'montant_paye' => 0,
            'montant_restant' => 300000,
            'statut' => 'impayé',
            'date_echeance' => now()->toDateString(),
        ]);

        $transaction = Transaction::create([
            'user_id' => $user->id,
            'paiement_id' => $paiement->id,
            'type' => 'rent_payment',
            'montant' => 300000,
            'statut' => 'en_attente',
            'gateway_token' => 'rent-token-idem-123',
            'payment_gateway' => 'paydunya',
            'mode_paiement' => 'wave',
        ]);

        $this->mock(\App\Services\BailService::class, function ($mock) {
            $mock->shouldReceive('genererLoyersMensuels')->once();
            $mock->shouldReceive('genererEtStockerPdf')->once();
        });

        $payload = [
            'data' => [
                'status' => 'completed',
                'transaction_id' => 'TXN-IDEM-123',
                'invoice' => [
                    'token' => 'rent-token-idem-123',
                    'total_amount' => 300000
                ]
            ]
        ];

        // Premier webhook : traitement normal
        $response1 = $this->withHeaders($this->getValidHeaders())
                         ->postJson('/api/webhook/paydunya', $payload);
        $response1->assertStatus(200);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'statut' => 'valide',
        ]);
        $this->assertDatabaseHas('paiements', [
            'id' => $paiement->id,
            'statut' => 'payé',
        ]);

        // Deuxième webhook identique : doit être ignoré (idempotence)
        $response2 = $this->withHeaders($this->getValidHeaders())
                         ->postJson('/api/webhook/paydunya', $payload);
        $response2->assertStatus(200);

        // La transaction doit rester valide (pas de retour en arrière)
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'statut' => 'valide',
        ]);
        // Le paiement doit rester payé une seule fois
        $this->assertDatabaseHas('paiements', [
            'id' => $paiement->id,
            'statut' => 'payé',
            'montant_paye' => 300000,
            'montant_restant' => 0,
        ]);
        // Le montant payé ne doit pas avoir été doublé
        $this->assertDatabaseMissing('paiements', [
            'id' => $paiement->id,
            'montant_paye' => 600000,
        ]);
    }

    // ════════════════════════════════════════════════════
    // TESTS DE SIGNATURE PAYDUNYA
    // ════════════════════════════════════════════════════

    /** @test */
    public function le_webhook_paydunya_accepte_un_hash_valide(): void
    {
        config(['services.paydunya.master_key' => 'test-master-key-paydunya']);

        $hash = hash('sha512', 'test-master-key-paydunya');

        $response = $this->withHeaders([
            'PAYDUNYA-MASTER-KEY' => $hash,
        ])->postJson('/api/webhook/paydunya', [
            'data' => [
                'status' => 'completed',
                'hash' => $hash,
                'invoice' => [
                    'token' => 'token-test-valide',
                    'total_amount' => 1000
                ]
            ]
        ]);

        // Le token n'existe pas en base, donc 404 mais la signature est acceptée (pas de 403)
        $response->assertStatus(404);
        $response->assertJson(['error' => 'Transaction introuvable']);
    }

    /** @test */
    public function le_webhook_paydunya_rejette_un_hash_invalide(): void
    {
        config(['services.paydunya.master_key' => 'test-master-key-paydunya']);

        $response = $this->withHeaders([
            'PAYDUNYA-MASTER-KEY' => 'hash-invalide',
        ])->postJson('/api/webhook/paydunya', [
            'data' => [
                'status' => 'completed',
                'invoice' => ['token' => 'token-test']
            ]
        ]);

        $response->assertStatus(403)
                 ->assertJson(['error' => 'Invalid signature']);
    }

    // ═════════════════════════════════════════════════════
    // TESTS DE SIGNATURE BICTORYS
    // ════════════════════════════════════════════════════

    /** @test */
    public function le_webhook_bictorys_accepte_un_secret_statique_valide(): void
    {
        config(['services.bictorys.webhook_secret' => 'test-secret-bictorys']);

        $rawBody = json_encode([
            'data' => [
                'status' => 'completed',
                'token' => 'token-test-bictorys-static'
            ]
        ]);

        $request = \Illuminate\Http\Request::create(
            '/api/webhook/bictorys',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_SECRET_KEY' => 'test-secret-bictorys'],
            $rawBody
        );

        $gateway = app(\App\Gateways\BictorysGateway::class);
        $result = $gateway->verifyWebhook($request);

        $this->assertTrue($result);
    }

    /** @test */
    public function le_webhook_bictorys_rejette_un_secret_statique_invalide(): void
    {
        config(['services.bictorys.webhook_secret' => 'test-secret-bictorys']);

        $rawBody = json_encode([
            'data' => [
                'status' => 'completed',
                'token' => 'token-test-bictorys'
            ]
        ]);

        $request = \Illuminate\Http\Request::create(
            '/api/webhook/bictorys',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_SECRET_KEY' => 'secret-invalide'],
            $rawBody
        );

        $gateway = app(\App\Gateways\BictorysGateway::class);
        $result = $gateway->verifyWebhook($request);

        $this->assertFalse($result);
    }

    /** @test */
    public function le_webhook_bictorys_accepte_une_signature_hmac_valide(): void
    {
        config(['services.bictorys.webhook_secret' => 'test-hmac-secret-bictorys']);

        $timestamp = now()->timestamp;
        $rawBody = json_encode([
            'data' => [
                'status' => 'completed',
                'token' => 'token-hmac-test'
            ]
        ]);

        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, 'test-hmac-secret-bictorys');

        $request = \Illuminate\Http\Request::create(
            '/api/webhook/bictorys',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            ],
            $rawBody
        );

        $gateway = app(\App\Gateways\BictorysGateway::class);
        $result = $gateway->verifyWebhook($request);

        $this->assertTrue($result);
    }

    /** @test */
    public function le_webhook_bictorys_rejette_une_signature_hmac_invalide(): void
    {
        config(['services.bictorys.webhook_secret' => 'test-hmac-secret-bictorys']);

        $timestamp = now()->timestamp;
        $rawBody = json_encode([
            'data' => [
                'status' => 'completed',
                'token' => 'token-hmac-test'
            ]
        ]);

        $request = \Illuminate\Http\Request::create(
            '/api/webhook/bictorys',
            'POST',
            [],
            [],
            [],
            ['HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=signatureinvalide'],
            $rawBody
        );

        $gateway = app(\App\Gateways\BictorysGateway::class);
        $result = $gateway->verifyWebhook($request);

        $this->assertFalse($result);
    }

    /** @test */
    public function le_webhook_bictorys_rejette_un_timestamp_expire(): void
    {
        config(['services.bictorys.webhook_secret' => 'test-hmac-secret-bictorys']);

        $timestamp = now()->subMinutes(10)->timestamp;
        $rawBody = json_encode([
            'data' => [
                'status' => 'completed',
                'token' => 'token-hmac-test'
            ]
        ]);

        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, 'test-hmac-secret-bictorys');

        $request = \Illuminate\Http\Request::create(
            '/api/webhook/bictorys',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            ],
            $rawBody
        );

        $gateway = app(\App\Gateways\BictorysGateway::class);
        $result = $gateway->verifyWebhook($request);

        $this->assertFalse($result);
    }
}
