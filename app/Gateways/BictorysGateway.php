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

class BictorysGateway implements PaymentGatewayInterface
{
    // ═════════════════════════════════════════════════
    // CONFIGURATION
    // ═════════════════════════════════════════════════

    private function baseUrl(): string
    {
        return config('services.bictorys.api_url') ?? '';
    }

    private function apiKey(): string
    {
        return config('services.bictorys.api_key') ?? '';
    }

    private function privateKey(): string
    {
        return config('services.bictorys.private_key') ?? '';
    }

    private function webhookSecret(): string
    {
        return config('services.bictorys.webhook_secret') ?? '';
    }

    // ═════════════════════════════════════════════════
    // INITIATE CHECKOUT — CHECKOUT HÉBERGÉ OU DIRECT API
    // ═════════════════════════════════════════════════

    /**
     * Créer une session de paiement chez Bictorys.
     *
     * Deux modes :
     *   - Checkout hébergé (POST /v1/charges sans payment_type)
     *   - Direct API (POST /v1/charges?payment_type={type})
     *
     * @param  PaymentInitiationData  $data  Données de l'initiation
     * @return PaymentResponseDTO Données normalisées de la session de paiement
     */
    public function initiateCheckout(PaymentInitiationData $data): PaymentResponseDTO
    {
        $apiUrl = $this->baseUrl();
        $apiKey = $this->apiKey();

        if (! $apiUrl || ! $apiKey) {
            throw new \Exception('Configuration Bictorys manquante');
        }

        $url = $apiUrl.'/pay/v1/charges';
        $includePaymentType = false;
        $paymentType = $data->operator;

        // Vérifier si le parcours est Direct API (avec opérateur spécifique)
        // ou Checkout hébergé (sans payment_type)
        if ($data->operator && in_array($data->operator, ['wave_money', 'orange_money', 'maxit'])) {
            $includePaymentType = true;
        }

        $payload = [
            'amount' => (int) $data->amount,
            'currency' => 'XOF',
            'paymentReference' => $data->reference,
            'successRedirectUrl' => $data->context['return_url'] ?? config('app.url').'/paiement/succes',
            'ErrorRedirectUrl' => $data->context['cancel_url'] ?? config('app.url').'/paiement/annule',
            'customerObject' => [
                'fullName' => $data->context['full_name'] ?? 'Client Luwaas',
                'email' => $data->context['email'] ?? '',
                'phoneNumber' => $data->phone ?: null,
            ],
        ];

        if ($includePaymentType && $paymentType) {
            $url .= '?payment_type='.urlencode($paymentType);
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ])->post($url, $payload);

        if (! $response->successful()) {
            Log::error('Bictorys initiateCheckout failed', [
                'reference' => $data->reference,
                'operator' => $data->operator,
                'url' => $url,
                'response' => $response->json(),
            ]);
            throw new \Exception('Erreur Bictorys : '.($response['response_text'] ?? 'Inconnue'));
        }

        $result = $response->json();

        $transactionId = $result['transactionId'] ?? null;
        $redirectUrl = $result['redirectUrl'] ?? null;
        $link = $result['link'] ?? null;
        $qrCode = $result['qrCode'] ?? null;
        $message = $result['message'] ?? null;

        // Mettre à jour la transaction locale si on peut la retrouver
        try {
            $transaction = Transaction::where('reference', $data->reference)->first();
            if ($transaction) {
                $transaction->update([
                    'gateway_token' => $transactionId,
                    'payment_url' => $redirectUrl,
                    'gateway_used' => $this->getName(),
                ]);
            }
        } catch (\Exception $e) {
            Log::warning('Impossible de mettre à jour la transaction: '.$e->getMessage());
        }

        return new PaymentResponseDTO(
            transactionReference: $data->reference,
            providerReference: $transactionId,
            status: 'pending',
            checkoutUrl: $redirectUrl,
            deepLink: $link,
            qrCodeData: $qrCode,
            qrCodeType: $qrCode !== null ? 'base64' : null,
            phoneRequired: $this->requiresPhone($data->operator),
            expiresAt: null,
            instructions: $message ?? null,
            raw: $result,
        );
    }

    // ═════════════════════════════════════════════════
    // DIRECT PAYOUT
    // ═════════════════════════════════════════════════

    /**
     * Envoyer de l'argent directement au compte mobile d'un bailleur.
     */
    public function directPayout(string $recipient, float $amount, string $externalReference = ''): array
    {
        $apiUrl = $this->baseUrl();
        $apiKey = $this->apiKey();

        if (! $apiUrl || ! $apiKey) {
            throw new \Exception('Configuration Bictorys manquante');
        }

        $phoneNumber = $this->normalizePhoneNumber($recipient);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ])->post($apiUrl.'/v1/disbursement', [
            'amount' => (float) $amount,
            'currency' => 'XOF',
            'phone_number' => $phoneNumber,
            'narration' => 'Paiement loyer Luwaas',
            'reference' => $externalReference ?: uniqid(),
        ]);

        if (! $response->successful()) {
            $errorMessage = $response['response_text'] ?? 'Erreur inconnue';
            Log::error("Bictorys directPayout failed pour {$recipient}", [
                'montant' => $amount,
                'response' => $response->json(),
            ]);
            throw new \Exception('Échec reversement bailleur : '.$errorMessage);
        }

        Log::info("Bictorys PER réussi vers {$recipient}", ['montant' => $amount]);

        return $response->json();
    }

    // ═════════════════════════════════════════════════
    // WEBHOOK VERIFICATION
    // ═════════════════════════════════════════════════

    /**
     * Vérifier l'authenticité d'un webhook Bictorys.
     *
     * Deux modes documentés :
     *
     * Mode statique :
     *   - Header X-Secret-Key comparé à BICTORYS_WEBHOOK_SECRET.
     *
     * Mode HMAC activé :
     *   - Header X-Webhook-Signature au format sha256=<hex>
     *   - Header X-Webhook-Timestamp
     *   - HMAC-SHA256 du contenu "${timestamp}.${rawBody}" avec BICTORYS_WEBHOOK_SECRET
     *   - Tolérance temporelle de cinq minutes.
     */
    public function verifyWebhook(Request $request): bool
    {
        $webhookSecret = $this->webhookSecret();

        if (! $webhookSecret) {
            Log::error('Bictorys webhook secret missing in configuration');

            return false;
        }

        $payload = $request->getContent();
        if (! $payload) {
            Log::warning('Empty payload received for Bictorys webhook');

            return false;
        }

        // Mode HMAC activé : X-Webhook-Signature + X-Webhook-Timestamp
        $hmacSignature = $request->header('X-Webhook-Signature')
            ?? $request->server->get('HTTP_X_WEBHOOK_SIGNATURE');
        $timestamp = $request->header('X-Webhook-Timestamp')
            ?? $request->server->get('HTTP_X_WEBHOOK_TIMESTAMP');

        if ($hmacSignature && $timestamp) {
            $requestTime = \Carbon\Carbon::createFromTimestamp($timestamp);
            $now = \Carbon\Carbon::now();

            if (abs($now->diffInSeconds($requestTime)) > 300) {
                Log::warning('Bictorys webhook timestamp expired');

                return false;
            }

            $expectedSignature = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$payload, $webhookSecret);

            if (hash_equals($expectedSignature, $hmacSignature)) {
                return true;
            }

            Log::warning('Bictorys HMAC signature mismatch');

            return false;
        }

        // Mode statique : X-Secret-Key
        $secretKey = $request->header('X-Secret-Key')
            ?? $request->server->get('HTTP_X_SECRET_KEY');

        if ($secretKey && hash_equals($webhookSecret, $secretKey)) {
            return true;
        }

        Log::warning('Bictorys webhook: no valid signature or secret key found');

        return false;
    }

    // ═════════════════════════════════════════════════
    // WEBHOOK NORMALISATION
    // ═════════════════════════════════════════════════

    /**
     * Normaliser le payload webhook Bictorys.
     */
    public function normalizeWebhookPayload(Request $request): array
    {
        $token = $request->input('data.transaction_id')
            ?? $request->input('data.token')
            ?? $request->input('token')
            ?? '';

        $rawStatus = $request->input('data.status')
            ?? $request->input('status')
            ?? '';

        $status = match (strtolower($rawStatus)) {
            'completed', 'success', 'settled' => 'completed',
            'cancelled', 'canceled' => 'cancelled',
            'failed', 'error', 'declined' => 'failed',
            'pending', 'processing' => 'pending',
            default => $rawStatus,
        };

        $amount = (float) (
            $request->input('data.amount')
            ?? $request->input('transaction_amount')
            ?? $request->input('amount')
            ?? 0
        );

        $transactionRef = $request->input('data.transaction_id')
            ?? $request->input('external_id')
            ?? $request->input('reference')
            ?? $request->input('id')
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
    // ════════════════════════════════════════════════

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
                "Aucun taux PSP trouvé pour gateway=bictorys, operator={$operator}"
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
        return 'bictorys';
    }

    /**
     * Indique si Bictorys exige un numéro de téléphone pour initier un paiement.
     * Certains opérateurs (Wave, Orange Money, Maxit) requièrent un téléphone dans le Direct API.
     */
    public function requiresPhone(string $operator = ''): bool
    {
        $operator = strtolower($operator);

        if ($operator === 'wave_money' || $operator === 'wave') {
            return false; // Le paiement direct Wave ne requiert pas de téléphone selon la doc Bictorys
        }
        if ($operator === 'orange_money' || $operator === 'orange') {
            return false;
        }
        if ($operator === 'maxit') {
            return false;
        }

        return true;
    }

    // ════════════════════════════════════════════════
    // UTILITAIRES PRIVÉS
    // ════════════════════════════════════════════════

    /**
     * Normalise un numéro sénégalais au format E.164 (+221XXXXXXXXX).
     */
    private function normalizePhoneNumber(string $phoneNumber): string
    {
        if ($phoneNumber === null || trim($phoneNumber) === '') {
            return '';
        }

        $cleaned = preg_replace('/[^0-9]/', '', $phoneNumber);

        if ($cleaned === '') {
            return '';
        }

        if (preg_match('/^\+221/', $cleaned)) {
            return $cleaned;
        }

        if (preg_match('/^221/', $cleaned)) {
            return '+'.$cleaned;
        }

        if (preg_match('/^0/', $cleaned)) {
            return '+221'.substr($cleaned, 1);
        }

        return '+221'.$cleaned;
    }
}
