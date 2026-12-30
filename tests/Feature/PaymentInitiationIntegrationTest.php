<?php

namespace Tests\Feature;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentInitiationData;
use App\DTOs\PaymentResponseDTO;
use App\Gateways\PayDunyaGateway;
use App\Gateways\BictorysGateway;
use App\Models\Plan;
use App\Models\Proprietaire;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GatewayResolver;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentInitiationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paydunya.master_key' => 'test-master-key',
            'services.paydunya.private_key' => 'test-private-key',
            'services.paydunya.token' => 'test-token',
            'services.paydunya.mode' => 'test',
            'services.bictorys.api_url' => 'https://api.test.bictorys.com',
            'services.bictorys.api_key' => 'test-key',
            'app.url' => 'http://test.luwaas.sn',
        ]);
    }

    private function resolverMock(PaymentGatewayInterface $gateway): GatewayResolver
    {
        return new class($gateway) extends GatewayResolver {
            protected PaymentGatewayInterface $gateway;

            public function __construct(PaymentGatewayInterface $gateway)
            {
                $this->gateway = $gateway;
            }

            public function getActiveGateway(): PaymentGatewayInterface
            {
                return $this->gateway;
            }
        };
    }

    /** @test */
    public function initier_un_abonnement_retourne_un_payment_response_dto_via_paydunya(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'invoice_token' => 'facture_sub_integration',
                'url' => 'https://app.paydunya.com/pay/sub-integration',
            ], 200);
        });

        $this->app->instance(
            GatewayResolver::class,
            $this->resolverMock(new PayDunyaGateway())
        );

        $user = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::factory()->create(['user_id' => $user->id]);
        $plan = Plan::create([
            'slug' => 'starter',
            'name' => 'Starter',
            'tier' => 'starter',
            'billing_cycle' => 'monthly',
            'price_xof' => 5000,
            'is_active' => true,
        ]);

        $paymentService = app(PaymentService::class);
        $subscription = $paymentService->creerSubscription($proprietaire, $plan->id, 'wave');

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'SUB-INTEGRATION-REF',
            contextId: $subscription->id,
            contextType: 'subscription_payment',
            operator: 'wave',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $paymentService->initierAbonnement($subscription, $data);

        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertSame('facture_sub_integration', $response->providerReference);
        $this->assertSame('https://app.paydunya.com/pay/sub-integration', $response->checkoutUrl);
        $this->assertSame('pending', $response->status);
        $this->assertSame('SUB-INTEGRATION-REF', $response->transactionReference);
    }

    /** @test */
    public function initier_un_abonnement_avec_bictorys_retourne_checkout_url_et_deep_link(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'transactionId' => 'TXN-INTEGRATION-BICT',
                'redirectUrl' => 'https://api.test.bictorys.com/checkout/bict',
                'link' => 'https://pay.test.bictorys.com/bict/pay',
                'qrCode' => 'data:image/png;base64,abc123',
                'message' => 'Scannez pour payer',
            ], 200);
        });

        $this->app->instance(
            GatewayResolver::class,
            $this->resolverMock(new BictorysGateway())
        );

        $user = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::factory()->create(['user_id' => $user->id]);
        $plan = Plan::create([
            'slug' => 'pro',
            'name' => 'Pro',
            'tier' => 'pro',
            'billing_cycle' => 'monthly',
            'price_xof' => 15000,
            'is_active' => true,
        ]);

        $paymentService = app(PaymentService::class);
        $subscription = $paymentService->creerSubscription($proprietaire, $plan->id, 'wave');

        $data = new PaymentInitiationData(
            amount: 15000,
            currency: 'XOF',
            reference: 'SUB-INTEGRATION-REF',
            contextId: $subscription->id,
            contextType: 'subscription_payment',
            operator: 'wave',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $paymentService->initierAbonnement($subscription, $data);

        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertSame('TXN-INTEGRATION-BICT', $response->providerReference);
        $this->assertSame('https://api.test.bictorys.com/checkout/bict', $response->checkoutUrl);
        $this->assertSame('https://pay.test.bictorys.com/bict/pay', $response->deepLink);
        $this->assertSame('data:image/png;base64,abc123', $response->qrCodeData);
        $this->assertTrue($response->hasNativeQrCode());
        $this->assertTrue($response->hasPaymentUrl());
    }

    /** @test */
    public function le_tableau_payment_data_est_json_safe_et_exclut_raw(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'invoice_token' => 'facture_array_test',
                'url' => 'https://app.paydunya.com/pay/array',
            ], 200);
        });

        $this->app->instance(
            GatewayResolver::class,
            $this->resolverMock(new PayDunyaGateway())
        );

        $user = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::factory()->create(['user_id' => $user->id]);
        $plan = Plan::create([
            'slug' => 'enterprise',
            'name' => 'Enterprise',
            'tier' => 'enterprise',
            'billing_cycle' => 'yearly',
            'price_xof' => 25000,
            'is_active' => true,
        ]);

        $paymentService = app(PaymentService::class);
        $subscription = $paymentService->creerSubscription($proprietaire, $plan->id, 'wave');

        $data = new PaymentInitiationData(
            amount: 25000,
            currency: 'XOF',
            reference: 'SUB-INTEGRATION-REF',
            contextId: $subscription->id,
            contextType: 'subscription_payment',
            operator: 'wave',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $paymentService->initierAbonnement($subscription, $data);
        $array = $response->toArray();

        $this->assertIsArray($array);
        $this->assertArrayNotHasKey('raw', $array);
        $this->assertArrayHasKey('transaction_reference', $array);
        $this->assertArrayHasKey('provider_reference', $array);
        $this->assertArrayHasKey('status', $array);
        $this->assertArrayHasKey('checkout_url', $array);
        $this->assertArrayHasKey('phone_required', $array);
        $this->assertArrayHasKey('has_native_qr_code', $array);
        $this->assertArrayHasKey('has_payment_url', $array);
        $this->assertTrue($array['has_payment_url']);
        $this->assertFalse($array['has_native_qr_code']);
    }

    /** @test */
    public function renouveler_un_abonnement_cree_un_nouveau_payment_response(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'invoice_token' => 'facture_renewal_test',
                'url' => 'https://app.paydunya.com/pay/renewal',
            ], 200);
        });

        $this->app->instance(
            GatewayResolver::class,
            $this->resolverMock(new PayDunyaGateway())
        );

        $user = User::factory()->proprietaire()->create();
        $proprietaire = Proprietaire::factory()->create([
            'user_id' => $user->id,
            'subscription_status' => 'actif',
        ]);
        $plan = Plan::create([
            'slug' => 'starter',
            'name' => 'Starter',
            'tier' => 'starter',
            'billing_cycle' => 'monthly',
            'price_xof' => 5000,
            'is_active' => true,
        ]);

        $paymentService = app(PaymentService::class);

        // Créer un ancien abonnement actif
        $oldSubscription = Subscription::create([
            'proprietaire_id' => $proprietaire->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'amount' => 5000,
            'payment_gateway' => 'paydunya',
            'payment_method' => 'wave',
            'reference' => 'SUB-OLD-001',
        ]);

        $response = $paymentService->renouvelerAbonnement(
            $proprietaire,
            $plan->id,
            'wave',
            '+221701234567',
            '127.0.0.1'
        );

        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertSame('facture_renewal_test', $response->providerReference);
        $this->assertSame('pending', $response->status);
        // L'ancien abonnement doit être passé en renouvelé
        $this->assertSame('renewed', $oldSubscription->fresh()->status);
    }
}
