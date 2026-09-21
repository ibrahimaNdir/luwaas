<?php

namespace App\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\Exceptions\PspFeeNotFoundException;
use App\Models\CommissionRate;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BictorysGateway implements PaymentGatewayInterface
{
    // ═══════════════════════════════════════════
    // INTERFACE MÉTHODES
    // ═══════════════════════════════════════════

    /**
     * Créer une invoice de paiement chez Bictorys.
     */
    public function initiateCheckout(Transaction $transaction, array $options): array
    {
        $apiUrl = config('services.bictorys.api_url');
        $apiKey = config('services.bictorys.api_key');
        $privateKey = config('services.bictorys.private_key');

        if (!$apiUrl || !$apiKey || !$privateKey) {
            throw new \Exception('Configuration Bictorys manquante');
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->post($apiUrl . '/v1/checkout/create', [
            'amount'       => (int) $transaction->montant,
            'currency'     => 'XOF',
            'external_id'  => $transaction->reference,
            'phone_number' => $this->getPhoneNumberFromTransaction($transaction),
            'narration'    => $options['description'] ?? 'Paiement Luwaas',
            'channel'      => $options['channel'] ?? 'wave',
        ]);

        if (!$response->successful()) {
            Log::error('Bictorys initiateCheckout failed', [
                'transaction_id' => $transaction->id,
                'response'       => $response->json(),
            ]);
            throw new \Exception('Erreur Bictorys : ' . ($response['response_text'] ?? 'Inconnue'));
        }

        $result = $response->json();
        $token = $result['token'] ?? null;
        $paymentUrl = $result['payment_url'] ?? $result['redirect_url'] ?? null;

        $transaction->update(['gateway_token' => $token]);

        Log::info('Bictorys checkout créé', [
            'transaction_id' => $transaction->id,
            'token'          => $token,
        ]);

        return [
            'token'       => $token,
            'payment_url' => $paymentUrl,
            'raw'         => $result,
        ];
    }

    /**
     * Envoyer de l'argent directement au compte mobile d'un bailleur.
     */
    public function directPayout(string $recipient, float $amount): array
    {
        $apiUrl = config('services.bictorys.api_url');
        $apiKey = config('services.bictorys.api_key');
        $privateKey = config('services.bictorys.private_key');

        if (!$apiUrl || !$apiKey || !$privateKey) {
            throw new \Exception('Configuration Bictorys manquante');
        }

        $phoneNumber = $this->normalizePhoneNumber($recipient);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->post($apiUrl . '/v1/disbursement', [
            'amount'       => (float) $amount,
            'currency'     => 'XOF',
            'phone_number' => $phoneNumber,
            'narration'    => 'Paiement loyer Luwaas',
            'reference'    => uniqid(),
        ]);

        if (!$response->successful()) {
            $errorMessage = $response['response_text'] ?? 'Erreur inconnue';
            Log::error("Bictorys directPayout failed pour {$recipient}", [
                'montant'  => $amount,
                'response' => $response->json(),
            ]);
            throw new \Exception('Échec reversement bailleur : ' . $errorMessage);
        }

        Log::info("Bictorys PER réussi vers {$recipient}", ['montant' => $amount]);

        return $response->json();
    }

    /**
     * Vérifier l'authenticité d'un webhook Bictorys.
     */
    public function verifyWebhook(Request $request): bool
    {
        $webhookSecret = config('services.bictorys.webhook_secret');

        if (!$webhookSecret) {
            Log::error('Bictorys webhook secret missing in configuration');
            return false;
        }

        $payload = $request->getContent();
        if (!$payload) {
            Log::warning('Empty payload received for Bictorys webhook');
            return false;
        }

        $signature = $request->header('BICTORYS-SIGNATURE');
        if (!$signature) {
            Log::warning('BICTORYS-SIGNATURE header missing in webhook request');
            return false;
        }

        $expectedSignature = hash_hmac('sha256', $payload, $webhookSecret);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Normaliser le payload webhook Bictorys.
     */
    public function normalizeWebhookPayload(Request $request): array
    {
        $token = $request->input('data.token')
            ?? $request->input('transaction_token')
            ?? $request->input('token')
            ?? '';

        $rawStatus = $request->input('data.status')
            ?? $request->input('status')
            ?? '';

        $status = match (strtolower($rawStatus)) {
            'completed', 'success', 'settled' => 'completed',
            'cancelled', 'canceled'           => 'cancelled',
            'failed', 'error', 'declined'     => 'failed',
            'pending', 'processing'           => 'pending',
            default                           => $rawStatus,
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
            'token'           => $token,
            'status'          => $status,
            'amount'          => $amount,
            'transaction_ref' => $transactionRef,
        ];
    }

    /**
     * Récupérer le taux PSP pour un opérateur.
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

    // ═══════════════════════════════════════════
    // MÉTHODES UTILITAIRES
    // ═══════════════════════════════════════════

    /**
     * Get the gateway name.
     */
    public function getName(): string
    {
        return 'bictorys';
    }

    /**
     * Récupère le numéro de téléphone depuis la transaction.
     */
    private function getPhoneNumberFromTransaction(Transaction $transaction): string
    {
        if (isset($transaction->paiement) && $transaction->paiement
            && isset($transaction->paiement->bail) && $transaction->paiement->bail
            && isset($transaction->paiement->bail->logement) && $transaction->paiement->bail->logement
            && isset($transaction->paiement->bail->logement->propriete) && $transaction->paiement->bail->logement->propriete
            && isset($transaction->paiement->bail->logement->propriete->proprietaire) && $transaction->paiement->bail->logement->propriete->proprietaire
            && !empty($transaction->paiement->bail->logement->propriete->proprietaire->telephone)
        ) {
            return $transaction->paiement->bail->logement->propriete->proprietaire->telephone;
        }

        return '';
    }

    /**
     * Normalise un numéro sénégalais au format E.164 (+221XXXXXXXXX).
     */
    private function normalizePhoneNumber(string $phoneNumber): string
    {
        if (preg_match('/^\+221/', $phoneNumber)) {
            return $phoneNumber;
        }

        if (preg_match('/^0/', $phoneNumber)) {
            return '+221' . substr($phoneNumber, 1);
        }

        if (preg_match('/^221/', $phoneNumber)) {
            return '+' . $phoneNumber;
        }

        return '+221' . $phoneNumber;
    }
}