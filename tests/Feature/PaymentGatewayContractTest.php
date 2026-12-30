<?php

namespace Tests\Feature;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentInitiationData;
use App\DTOs\PaymentResponseDTO;
use App\Gateways\BictorysGateway;
use App\Gateways\PayDunyaGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentGatewayContractTest extends TestCase
{
    /** @test */
    public function paydunya_gateway_implémente_l_interface(): void
    {
        $this->assertInstanceOf(PaymentGatewayInterface::class, new PayDunyaGateway());
    }

    /** @test */
    public function bictorys_gateway_implémente_l_interface(): void
    {
        $this->assertInstanceOf(PaymentGatewayInterface::class, new BictorysGateway());
    }

    /** @test */
    public function toutes_les_methodes_de_l_interface_sont_presentes_chez_paydunya(): void
    {
        $gateway = new PayDunyaGateway();

        $this->assertTrue(method_exists($gateway, 'initiateCheckout'));
        $this->assertTrue(method_exists($gateway, 'directPayout'));
        $this->assertTrue(method_exists($gateway, 'verifyWebhook'));
        $this->assertTrue(method_exists($gateway, 'normalizeWebhookPayload'));
        $this->assertTrue(method_exists($gateway, 'getPspRate'));
        $this->assertTrue(method_exists($gateway, 'getName'));
        $this->assertTrue(method_exists($gateway, 'requiresPhone'));
    }

    /** @test */
    public function toutes_les_methodes_de_l_interface_sont_presentes_chez_bictorys(): void
    {
        $gateway = new BictorysGateway();

        $this->assertTrue(method_exists($gateway, 'initiateCheckout'));
        $this->assertTrue(method_exists($gateway, 'directPayout'));
        $this->assertTrue(method_exists($gateway, 'verifyWebhook'));
        $this->assertTrue(method_exists($gateway, 'normalizeWebhookPayload'));
        $this->assertTrue(method_exists($gateway, 'getPspRate'));
        $this->assertTrue(method_exists($gateway, 'getName'));
        $this->assertTrue(method_exists($gateway, 'requiresPhone'));
    }

    /** @test */
    public function initiate_checkout_retourne_un_payment_response_dto_paydunya(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'invoice_token' => 'facture_contract_test',
                'url' => 'https://app.paydunya.com/pay/contract',
            ], 200);
        });

        $gateway = new PayDunyaGateway();

        $data = new PaymentInitiationData(
            amount: 10000,
            currency: 'XOF',
            reference: 'TEST-CONTRACT-001',
            contextId: 1,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $gateway->initiateCheckout($data);

        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertSame('TEST-CONTRACT-001', $response->transactionReference);
        $this->assertSame('facture_contract_test', $response->providerReference);
        $this->assertSame('pending', $response->status);
        $this->assertSame('https://app.paydunya.com/pay/contract', $response->checkoutUrl);
    }

    /** @test */
    public function initiate_checkout_retourne_un_payment_response_dto_bictorys(): void
    {
        config([
            'services.bictorys.api_url' => 'https://api.test.bictorys.com',
            'services.bictorys.api_key' => 'test-key',
        ]);

        Http::fake(function ($request) {
            return Http::response([
                'transactionId' => 'TXN-CONTRACT-001',
                'redirectUrl' => 'https://api.test.bictorys.com/checkout/contract',
            ], 200);
        });

        $gateway = new BictorysGateway();

        $data = new PaymentInitiationData(
            amount: 10000,
            currency: 'XOF',
            reference: 'TEST-CONTRACT-002',
            contextId: 2,
            contextType: 'rent_payment',
            operator: 'wave_money',
            journey: 'phone_push',
            phone: '+221701234567',
            context: [],
        );

        $response = $gateway->initiateCheckout($data);

        $this->assertInstanceOf(PaymentResponseDTO::class, $response);
        $this->assertSame('TEST-CONTRACT-002', $response->transactionReference);
        $this->assertSame('TXN-CONTRACT-001', $response->providerReference);
        $this->assertSame('pending', $response->status);
        $this->assertSame('https://api.test.bictorys.com/checkout/contract', $response->checkoutUrl);
    }

    /** @test */
    public function get_name_retourne_l_identifiant_correct_pour_chaque_gateway(): void
    {
        $this->assertSame('paydunya', (new PayDunyaGateway())->getName());
        $this->assertSame('bictorys', (new BictorysGateway())->getName());
    }

    /** @test */
    public function requires_phone_retourne_un_booleen_pour_les_operateurs_connus(): void
    {
        $paydunya = new PayDunyaGateway();
        $bictorys = new BictorysGateway();

        $this->assertIsBool($paydunya->requiresPhone('wave_money'));
        $this->assertIsBool($paydunya->requiresPhone('orange_money'));
        $this->assertIsBool($paydunya->requiresPhone('free_money'));
        $this->assertIsBool($paydunya->requiresPhone('unknown_operator'));

        $this->assertIsBool($bictorys->requiresPhone('wave_money'));
        $this->assertIsBool($bictorys->requiresPhone('orange_money'));
        $this->assertIsBool($bictorys->requiresPhone('maxit'));
        $this->assertIsBool($bictorys->requiresPhone('unknown_operator'));
    }

    /** @test */
    public function payment_response_dto_to_array_exclut_le_champ_raw(): void
    {
        $dto = new PaymentResponseDTO(
            transactionReference: 'TEST-REF',
            providerReference: 'PROV-REF',
            status: 'pending',
            checkoutUrl: 'https://example.com/pay',
            deepLink: null,
            qrCodeData: null,
            qrCodeType: null,
            phoneRequired: true,
            expiresAt: null,
            instructions: 'Veuillez payer.',
            raw: ['sensible' => 'ne pas exposer'],
        );

        $array = $dto->toArray();

        $this->assertArrayNotHasKey('raw', $array);
        $this->assertArrayHasKey('transaction_reference', $array);
        $this->assertArrayHasKey('provider_reference', $array);
        $this->assertArrayHasKey('status', $array);
        $this->assertArrayHasKey('checkout_url', $array);
        $this->assertArrayHasKey('phone_required', $array);
        $this->assertArrayHasKey('has_native_qr_code', $array);
        $this->assertArrayHasKey('has_payment_url', $array);
    }
}
