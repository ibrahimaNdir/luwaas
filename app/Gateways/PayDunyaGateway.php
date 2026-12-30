<?php

namespace App\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentInitiationData;
use App\DTOs\PaymentResponseDTO;
use App\Exceptions\PspFeeNotFoundException;
use App\Models\CommissionRate;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PayDunyaGateway implements PaymentGatewayInterface
{
    // ═════════════════════════════════════════════════
    // CONFIGURATION
    // ═════════════════════════════════════════════════

    private function baseUrl(): string
    {
        $mode = config('services.paydunya.mode', 'test');

        return $mode === 'live'
            ? 'https://app.paydunya.com/api/v1'
            : 'https://app.paydunya.com/sandbox-api/v1';
    }

    private function headers(): array
    {
        return [
            'PAYDUNYA-MASTER-KEY' => config('services.paydunya.master_key'),
            'PAYDUNYA-PRIVATE-KEY' => config('services.paydunya.private_key'),
            'PAYDUNYA-TOKEN' => config('services.paydunya.token'),
            'Content-Type' => 'application/json',
        ];
    }

    // ═════════════════════════════════════════════════
    // INITIATE CHECKOUT — SOFTPAY PAR OPÉRATEUR SÉNÉGALAIS
    // ══════════════════════════════════════════════════

    /**
     * Créer une session de paiement via le SoftPay de PayDunya.
     *
     * Chaque opérateur sénégalais a son propre endpoint SoftPay.
     * Le téléphone est transmis pour les opérateurs qui l'exigent.
     *
     * @param  PaymentInitiationData  $data  Données de l'initiation
     * @return PaymentResponseDTO Données normalisées de la session de paiement
     */
    public function initiateCheckout(PaymentInitiationData $data): PaymentResponseDTO
    {
        $endpoint = $this->resolveSoftPayEndpoint($data->operator);

        if ($endpoint === null) {
            throw new \Exception("Opérateur non supporté par PayDunya : {$data->operator}");
        }

        $payload = $this->buildSoftPayPayload($data);

        $response = Http::withHeaders($this->headers())
            ->post($this->baseUrl().$endpoint, $payload);

        if (! $response->successful()) {
            Log::error('PayDunya initiateCheckout failed', [
                'reference' => $data->reference,
                'operator' => $data->operator,
                'endpoint' => $endpoint,
                'response' => $response->json(),
            ]);
            throw new \Exception('Erreur PayDunya : '.($response['response_text'] ?? 'Inconnue'));
        }

        // Récupérer l'URL de paiement
        try {
            $json = $response->json();

        if (! is_array($json)) {
            throw new \Exception('Erreur PayDunya : réponse malformée');
        }
        } catch (\Throwable $e) {
            throw new \Exception('Erreur PayDunya : réponse JSON malformée');
        }

        if (! is_array($json)) {
            throw new \Exception('Erreur PayDunya : réponse malformée');
        }

        // Récupérer l'URL de paiement
        $paymentUrl = $json['url'] ?? null;
        $omUrl = $json['other_url']['om_url'] ?? null;
        $maxitUrl = $json['other_url']['maxit_url'] ?? null;

        // Récupérer le token de facture pour le suivi
        $invoiceToken = $json['invoice_token'] ?? null;
        if (! $invoiceToken) {
            $invoiceToken = $json['token'] ?? null;
        }

        if (! $invoiceToken) {
            throw new \Exception('Erreur PayDunya : token de facture manquant');
        }

        // Mettre à jour la transaction locale si on peut la retrouver
        try {
            $transaction = Transaction::where('reference', $data->reference)->first();
            if ($transaction) {
                $transaction->update([
                    'gateway_token' => $invoiceToken,
                    'payment_url' => $paymentUrl,
                    'gateway_used' => $this->getName(),
                ]);
            }
        } catch (\Exception $e) {
            Log::warning('Impossible de mettre à jour la transaction: '.$e->getMessage());
        }

        return new PaymentResponseDTO(
            transactionReference: $data->reference,
            providerReference: $invoiceToken,
            status: 'pending',
            checkoutUrl: $paymentUrl,
            deepLink: null,
            qrCodeData: null,
            qrCodeType: null,
            phoneRequired: $this->requiresPhone($data->operator),
            expiresAt: null,
            instructions: 'Veuillez finaliser le paiement sur votre application mobile money.',
            raw: $response->json(),
        );
    }

    // ═════════════════════════════════════════════════
    // SOFTPAY ENDPOINTS PAR OPÉRATEUR
    // ═════════════════════════════════════════════════

    /**
     * Résoudre l'endpoint SoftPay selon l'opérateur.
     *
     * @param  string  $operator  wave_money, orange_money, free_money, etc.
     * @return string|null Endpoint SoftPay ou null si non supporté
     */
    private function resolveSoftPayEndpoint(string $operator): ?string
    {
        return match ($operator) {
            'wave_money', 'wave' => '/softpay/wave-senegal',
            'orange_money', 'orange' => '/softpay/new-orange-money-senegal',
            'free_money', 'free' => '/softpay/free-money-senegal',
            default => null,
        };
    }

    /**
     * Construire le payload SoftPay selon l'opérateur.
     *
     * @param  PaymentInitiationData $data
     * @return array
     */
    private function buildSoftPayPayload(PaymentInitiationData $data): array
    {
        $payload = [
            'amount' => (int) $data->amount,
            'description' => $data->context['description'] ?? 'Paiement Luwaas',
        ];

        // Le numéro de téléphone est transmis selon l'opérateur
        $phone = $data->phone;

        switch ($data->operator) {
            case 'wave_money':
            case 'wave':
                $payload['wave_senegal_fullName'] = $data->context['full_name'] ?? 'Client Luwaas';
                $payload['wave_senegal_email'] = $data->context['email'] ?? '';
                $payload['wave_senegal_phone'] = $phone ?? '';
                $payload['wave_senegal_payment_token'] = $data->context['invoice_token'] ?? null;
                break;

            case 'orange_money':
            case 'orange':
                $payload['customer_name'] = $data->context['full_name'] ?? 'Client Luwaas';
                $payload['customer_email'] = $data->context['email'] ?? '';
                $payload['phone_number'] = $phone ?? '';
                $payload['invoice_token'] = $data->context['invoice_token'] ?? null;
                break;

            case 'free_money':
            case 'free':
                $payload['customer_name'] = $data->context['full_name'] ?? 'Client Luwaas';
                $payload['customer_email'] = $data->context['email'] ?? '';
                $payload['phone_number'] = $phone ?? '';
                $payload['payment_token'] = $data->context['invoice_token'] ?? null;
                break;
        }

        return $payload;
    }

    // ═════════════════════════════════════════════════
    // DIRECT PAYOUT
    // ═════════════════════════════════════════════════

    /**
     * Envoyer de l'argent directement à un bailleur.
     */
    public function directPayout(string $recipient, float $amount, string $externalReference = ''): array
    {
        $response = Http::withHeaders($this->headers())
            ->post($this->baseUrl().'/direct-pay/credit-account', [
                'account_alias' => $recipient,
                'amount' => (int) $amount,
                'external_reference' => $externalReference,
            ]);

        if (! $response->successful()) {
            $errorMessage = $response['response_text'] ?? 'Erreur inconnue';
            Log::error("PayDunya directPayout failed pour {$recipient}", [
                'montant' => $amount,
                'response' => $response->json(),
            ]);
            throw new \Exception('Échec reversement bailleur : '.$errorMessage);
        }

        Log::info("PayDunya PER réussi vers {$recipient}", ['montant' => $amount]);

        return $response->json();
    }

    // ═════════════════════════════════════════════════
    // WEBHOOK VERIFICATION
    // ═════════════════════════════════════════════════

    /**
     * Vérifier l'authenticité d'un webhook PayDunya.
     *
     * Protocole IPN PayDunya documenté :
     *   hash('sha512', master_key) comparé au champ data.hash
     *   Comparaison sécurisée via hash_equals()
     *
     * Aucun mécanisme HMAC non documenté n'est utilisé.
     */
    public function verifyWebhook(Request $request): bool
    {
        $masterKey = config('services.paydunya.master_key');

        if (! $masterKey) {
            Log::error('PayDunya master key missing in configuration');

            return false;
        }

        $expectedHash = hash('sha512', $masterKey);

        // Le protocole IPN PayDunya documente la comparaison de hash('sha512', master_key)
        // avec le champ data.hash.
        $payloadHash = $request->input('data.hash');

        if ($payloadHash && hash_equals($expectedHash, $payloadHash)) {
            return true;
        }

        // Rétrocompatibilité : accepte également l'en-tête PAYDUNYA-MASTER-KEY
        $headerHash = $request->header('PAYDUNYA-MASTER-KEY');

        if ($headerHash && hash_equals($expectedHash, $headerHash)) {
            return true;
        }

        return false;
    }

    // ═════════════════════════════════════════════════
    // WEBHOOK NORMALISATION
    // ═════════════════════════════════════════════════

    /**
     * Normaliser le payload webhook PayDunya.
     */
    public function normalizeWebhookPayload(Request $request): array
    {
        $token = $request->input('data.invoice.token')
            ?? $request->input('data.token')
            ?? $request->input('token')
            ?? '';

        $rawStatus = $request->input('data.status')
            ?? $request->input('status')
            ?? '';

        $status = match (strtolower($rawStatus)) {
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'failed' => 'failed',
            'pending' => 'pending',
            default => $rawStatus,
        };

        $amount = (float) (
            $request->input('data.invoice.total_amount')
            ?? $request->input('data.total_amount')
            ?? $request->input('total_amount')
            ?? 0
        );

        $transactionRef = $request->input('data.transaction_id')
            ?? $request->input('transaction_id')
            ?? $token;

        return [
            'token' => $token,
            'status' => $status,
            'amount' => $amount,
            'transaction_ref' => $transactionRef,
        ];
    }

    // ═════════════════════════════════════════════════
    // PSP RATE
    // ═════════════════════════════════════════════════

    /**
     * Récupérer le taux de commission PSP pour un opérateur.
     */
    public function getPspRate(string $operator): float
    {
        $rate = CommissionRate::where('operator', $operator)
            ->whereDate('valid_from', '<=', today())
            ->where(function ($q) {
                $q->whereNull('valid_to')
                    ->orWhereDate('valid_to', '>=', today());
            })
            ->orderByDesc('valid_from')
            ->value('rate_percent');

        if ($rate === null) {
            throw new PspFeeNotFoundException(
                "Aucun taux PSP trouvé pour gateway=paydunya, operator={$operator}"
            );
        }

        return (float) $rate;
    }

    // ═════════════════════════════════════════════════
    // METADATA
    // ═════════════════════════════════════════════════

    /**
     * Get the gateway name.
     */
    public function getName(): string
    {
        return 'paydunya';
    }

    /**
     * Indique si PayDunya exige un numéro de téléphone pour initier un paiement.
     * Certains opérateurs (Wave, Orange Money, Free Money) requièrent un téléphone.
     */
    public function requiresPhone(string $operator = ''): bool
    {
        $operator = strtolower($operator);

        if ($operator === 'wave_money' || $operator === 'wave') {
            return true;
        }
        if ($operator === 'orange_money' || $operator === 'orange') {
            return true;
        }
        if ($operator === 'free_money' || $operator === 'free') {
            return true;
        }

        return false;
    }
}
