<?php

namespace Tests\Feature;

use App\DTOs\PaymentInitiationData;
use App\DTOs\PaymentResponseDTO;
use App\Gateways\BictorysGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BictorysGatewayTest extends TestCase
{
    use RefreshDatabase;
    private BictorysGateway $gateway;

    public function setUp(): void
    {
        parent::setUp();

        config([
            'services.bictorys.api_url' => 'https://api.test.bictorys.com',
        ]);

        $this->gateway = new BictorysGateway();
    }

    /** @test */
    public function edition_checkout_heberge_renvoie_redirect_url(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'transactionId' => 'TXN-888-XYZ',
                'redirectUrl' => 'https://api.test.bictorys.com/checkout/abc123',
                'message' => 'Veuillez finaliser votre paiement',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 10000,
            currency: 'XOF',
            reference: 'TEST-BICT-001',
            contextId: 10,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertInstanceOf(PaymentInitiationData::class, $data);
        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertEquals('TEST-BICT-001', $response->transactionReference);
        $this->assertEquals('TXN-888-XYZ', $response->providerReference);
        $this->assertEquals('pending', $response->status);
        $this->assertEquals('https://api.test.bictorys.com/checkout/abc123', $response->checkoutUrl);
        $this->assertNull($response->deepLink);
        $this->assertNull($response->qrCodeData);
        $this->assertNull($response->qrCodeType);
        $this->assertFalse($response->phoneRequired);
        $this->assertNotEmpty($response->instructions);
    }

    /** @test */
    public function direct_api_wave_money_retourne_redirect_url_et_lien(): void
    {
        Http::fake(function ($request) {
            $body = json_decode($request->body(), true);

            $this->assertStringContainsString('payment_type=wave_money', $request->url());
            $this->assertSame(15000, (int) $body['amount']);
            $this->assertSame('+221701234567', $body['customerObject']['phoneNumber'] ?? '');

            return Http::response([
                'transactionId' => 'DIRECT-WAVE-444',
                'redirectUrl' => 'https://pay.test.bictorys.com/wave/abc',
                'link' => 'https://pay.test.bictorys.com/wave/abc/pay',
                'qrCode' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA',
                'message' => 'Scannez le QR Code pour payer',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 15000,
            currency: 'XOF',
            reference: 'TEST-DIRECT-WAVE',
            contextId: 20,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [
                'fullName' => 'Client Direct',
                'email' => 'client@example.com',
            ],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('https://pay.test.bictorys.com/wave/abc', $response->checkoutUrl);
        $this->assertEquals('https://pay.test.bictorys.com/wave/abc/pay', $response->deepLink);
        $this->assertEquals('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAA', $response->qrCodeData);
        $this->assertEquals('base64', $response->qrCodeType);
        $this->assertTrue($response->hasNativeQrCode());
        $this->assertTrue($response->hasPaymentUrl());
    }

    /** @test */
    public function edition_checkout_heberge_sans_telephone(): void
    {
        Http::fake(function () {
            return Http::response([
                'transactionId' => 'TXN-WO-PHONE',
                'redirectUrl' => 'https://api.test.bictorys.com/checkout/wo-phone',
            ], 200);
        });

        $data = new PaymentInitiationData(
            amount: 5000,
            currency: 'XOF',
            reference: 'TEST-WO-PHONE-001',
            contextId: 90,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: null,
            context: [],
        );

        $response = $this->gateway->initiateCheckout($data);

        $this->assertEquals('TXN-WO-PHONE', $response->providerReference);
        $this->assertEquals('https://api.test.bictorys.com/checkout/wo-phone', $response->checkoutUrl);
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
        $this->expectExceptionMessage('Erreur Bictorys');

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
        $this->expectExceptionMessage('Erreur Bictorys');

        $this->gateway->initiateCheckout($data);
    }

    /** @test */
    public function fonction_requete_phone_retourne_faux_pour_wave(): void
    {
        $this->assertFalse($this->gateway->requiresPhone('wave_money'));
        $this->assertFalse($this->gateway->requiresPhone('wave'));
        $this->assertTrue($this->gateway->requiresPhone('unknown_operator'));
    }

    /** @test */
    public function fonction_get_name_retourne_bictorys(): void
    {
        $this->assertSame('bictorys', $this->gateway->getName());
    }
}
