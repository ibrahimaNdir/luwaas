<?php

namespace Tests\Feature;

use App\DTOs\PaymentInitiationData;
use App\DTOs\PaymentResponseDTO;
use App\Gateways\PayDunyaGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayDunyaGatewayTest extends TestCase
{
    private PayDunyaGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paydunya.master_key' => 'test-master-key',
            'services.paydunya.private_key' => 'test-private-key',
            'services.paydunya.token' => 'test-token',
            'services.paydunya.mode' => 'test',
            'app.url' => 'http://test.luwaas.sn',
        ]);

        $this->gateway = new PayDunyaGateway();
    }

    /** @test */
    public function cree_une_facture_paydunya_avec_succes(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'invoice_token' => 'facture_abc123',
                'url' => 'https://app.paydunya.com/pay/abc123',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 10000,
            currency: 'XOF',
            reference: 'TEST-REF-001',
            contextId: 1,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [
                'description' => 'Paiement Luwaas',
                'store_tagline' => 'Paiement de loyer Luwaas',
                'cancel_url' => config('app.url').'/paiement/annule',
                'return_url' => config('app.url').'/paiement/succes',
                'callback_url' => config('app.url').'/api/webhook/paydunya',
                'custom_data' => [],
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertInstanceOf(PaymentInitiationData::class, $data);
        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertEquals('TEST-REF-001', $response->transactionReference);
        $this->assertEquals('facture_abc123', $response->providerReference);
        $this->assertEquals('pending', $response->status);
        $this->assertEquals('https://app.paydunya.com/pay/abc123', $response->checkoutUrl);
        $this->assertNull($response->deepLink);
        $this->assertNull($response->qrCodeData);
        $this->assertNull($response->qrCodeType);
        $this->assertTrue($response->phoneRequired);
        $this->assertNotEmpty($response->instructions);
    }

    /** @test */
    public function softpay_wave_senegal_envoie_bonnes_parametres(): void
    {
        Http::fake(function ($request) {
            $body = json_decode($request->body(), true);

            $this->assertStringContainsString('/softpay/wave-senegal', $request->url());
            $this->assertSame(15000, (int) $body['amount']);
            $this->assertStringContainsString('wave_senegal_phone', json_encode($body));
            $this->assertSame('Client Luwaas', $body['wave_senegal_fullName']);
            $this->assertSame('+221771234567', $body['wave_senegal_phone']);

            return Http::response([
                'invoice_token' => 'facture_wave_999',
                'url' => 'https://app.paydunya.com/pay/wave-999',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 15000,
            currency: 'XOF',
            reference: 'TEST-WAVE-001',
            contextId: 10,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221771234567',
            context: [
                'description' => 'Paiement Luwaas',
                'store_tagline' => 'Gestion locative',
                'cancel_url' => config('app.url').'/paiement/annule',
                'return_url' => config('app.url').'/paiement/succes',
                'callback_url' => config('app.url').'/api/webhook/paydunya',
                'custom_data' => [],
                'full_name' => 'Client Luwaas',
                'email' => 'client@example.com',
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('facture_wave_999', $response->providerReference);
        $this->assertEquals('https://app.paydunya.com/pay/wave-999', $response->checkoutUrl);
        $this->assertTrue($response->phoneRequired);
    }

    /** @test */
    public function softpay_orange_money_retourne_om_url_et_maxit_url(): void
    {
        Http::fake(function () {
            return Http::response([
                'invoice_token' => 'facture_orange_456',
                'url' => 'https://app.paydunya.com/pay/orange-456',
                'other_url' => [
                    'om_url' => 'https://om.paydunya.com/om-pay/456',
                    'maxit_url' => 'https://maxit.paydunya.com/maxit-pay/456',
                ],
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 20000,
            currency: 'XOF',
            reference: 'TEST-ORANGE-001',
            contextId: 20,
            contextType: 'rent_payment',
            operator: 'orange_money',
            journey: 'phone_push',
            phone: '+221779876543',
            context: [
                'description' => 'Paiement Luwaas',
                'store_tagline' => 'Gestion locative',
                'cancel_url' => config('app.url').'/paiement/annule',
                'return_url' => config('app.url').'/paiement/succes',
                'callback_url' => config('app.url').'/api/webhook/paydunya',
                'custom_data' => [],
                'full_name' => 'Client Orange Money',
                'email' => 'orange@example.com',
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('facture_orange_456', $response->providerReference);
        $this->assertEquals('https://app.paydunya.com/pay/orange-456', $response->checkoutUrl);
        $this->assertTrue($response->phoneRequired);
        $this->assertArrayHasKey('other_url', $response->raw);
        $this->assertSame('https://om.paydunya.com/om-pay/456', $response->raw['other_url']['om_url']);
    }

    /** @test */
    public function softpay_free_money_retourne_token_et_url(): void
    {
        Http::fake(function () {
            return Http::response([
                'invoice_token' => 'facture_free_789',
                'url' => 'https://app.paydunya.com/pay/free-789',
                'status' => 'completed',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 8000,
            currency: 'XOF',
            reference: 'TEST-FREE-001',
            contextId: 30,
            contextType: 'rent_payment',
            operator: 'free_money',
            journey: 'phone_push',
            phone: '+221781234567',
            context: [
                'description' => 'Paiement Luwaas',
                'store_tagline' => 'Gestion locative',
                'cancel_url' => config('app.url').'/paiement/annule',
                'return_url' => config('app.url').'/paiement/succes',
                'callback_url' => config('app.url').'/api/webhook/paydunya',
                'custom_data' => [],
                'full_name' => 'Client Free Money',
                'email' => 'free@example.com',
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('facture_free_789', $response->providerReference);
        $this->assertEquals('https://app.paydunya.com/pay/free-789', $response->checkoutUrl);
        $this->assertTrue($response->phoneRequired);
    }

    /** @test */
    public function operation_inconnue_lance_exception(): void
    {
        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-ERR-001',
            contextId: 40,
            contextType: 'rent_payment',
            operator: 'orange_money_cote_divoire',
            journey: 'phone_push',
            phone: '+221001234567',
            context: [],
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Opérateur non supporté par PayDunya');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function reponse_json_malformee_lance_exception(): void
    {
        Http::fake(function () {
            return Http::response(null, 200, ['Content-Type' => 'text/html']);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-MALFORMED-001',
            contextId: 50,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        try {
            $this->gateway->initiateCheckout($data);
            $this->fail('Une exception aurait dû être lancée');
        } catch (\Exception $e) {
            $this->assertStringContainsString('réponse JSON malformée', $e->getMessage());
        }
    }

    /** @test */
    public function reponse_sans_token_lance_exception(): void
    {
        Http::fake(function () {
            return Http::response([
                'url' => 'https://app.paydunya.com/pay/no-token',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-WITHOUT-TOKEN',
            contextId: 60,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        try {
            $this->gateway->initiateCheckout($data);
            $this->fail('Une exception aurait dû être lancée');
        } catch (\Exception $e) {
            $this->assertStringContainsString('token de facture manquant', $e->getMessage());
        }
    }

    /** @test */
    public function utilise_telephone_quand_est_present(): void
    {
        Http::fake(function ($request) {
            $body = json_decode($request->body(), true);

            $this->assertStringContainsString('/softpay/wave-senegal', $request->url());
            $this->assertSame('+221781234567', $body['wave_senegal_phone']);

            return Http::response([
                'invoice_token' => 'facture_phone_abc',
                'url' => 'https://app.paydunya.com/pay/wave-abc',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 12000,
            currency: 'XOF',
            reference: 'TEST-PHONE-001',
            contextId: 70,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221781234567',
            context: [
                'full_name' => 'Client Avec Telephone',
                'email' => 'tel@example.com',
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('facture_phone_abc', $response->providerReference);
    }

    /** @test */
    public function fonctionne_sans_telephone_quand_operateur_ne_lexige_pas(): void
    {
        Http::fake(function () {
            return Http::response([
                'invoice_token' => 'facture-sans-tel',
                'url' => 'https://app.paydunya.com/pay/without-phone',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 7000,
            currency: 'XOF',
            reference: 'TEST-NO-PHONE',
            contextId: 80,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: null,
            context: [],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('facture-sans-tel', $response->providerReference);
        $this->assertNull($data->phone);
    }

    /** @test */
    public function requete_http_400_lance_exception(): void
    {
        Http::fake(function () {
            return Http::response([
                'error' => 'bad_request',
                'message' => 'Invalid amount',
            ], 400);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-ERR-HTTP',
            contextId: 90,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Erreur PayDunya');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function requete_http_500_lance_exception(): void
    {
        Http::fake(function () {
            return Http::response([
                'error' => 'internal_error',
                'message' => 'Server error',
            ], 500);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-ERR-HTTP-500',
            contextId: 95,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Erreur PayDunya');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function requete_http_500_lance_exception_bis(): void
    {
        Http::fake(function () {
            return Http::response([
                'error' => 'bad_request',
                'message' => 'Déjà utilisé',
            ], 400);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-ERR-SESSION',
            contextId: 91,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Erreur PayDunya');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function requete_http_500_lance_exception_ter(): void
    {
        Http::fake(function () {
            return Http::response([
                'error' => 'internal_error',
                'message' => 'Session déjà créée',
            ], 500);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-ERR-SESSION-002',
            contextId: 100,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Erreur PayDunya');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function fonction_requete_phone_retourne_true_pour_wave(): void
    {
        $this->assertTrue($this->gateway->requiresPhone('wave_money'));
        $this->assertTrue($this->gateway->requiresPhone('wave'));
        $this->assertFalse($this->gateway->requiresPhone('unknown_operator'));
    }

    /** @test */
    public function fonction_get_name_retourne_paydunya(): void
    {
        $this->assertSame('paydunya', $this->gateway->getName());
    }
}
