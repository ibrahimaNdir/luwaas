<?php

namespace App\Services;

use App\Constants\PaymentStatus;
use App\Events\BailSigne;
use App\Models\Paiement;
use App\Models\PaymentOutbox;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WebhookService
{
    protected string $gatewayKey;

    protected GatewayResolver $gatewayResolver;

    public function __construct(
        protected BailService $bailService,
        protected LandlordEarningsService $landlordEarningsService,
        protected PayoutProcessorService $payoutProcessorService,
        GatewayResolver $gatewayResolver, string $gatewayKey = 'paydunya'
    ) {
        $this->gatewayKey = $gatewayKey;
        $this->gatewayResolver = $gatewayResolver;
    }

    // ════════════════════════════════════════════════════
    // HANDLER PRINCIPAL
    // ═══════════════════════════════════════════════════

    public function handle(Request $request): array
    {
        try {
            // 1. Résoudre le gateway spécifique
            $gateway = $this->gatewayResolver->resolve($this->gatewayKey);

            // 2. Vérifier la signature via le gateway
            if (! $gateway->verifyWebhook($request)) {
                Log::warning('❌ Signature webhook invalide', ['ip' => $request->ip()]);

                return ['error' => 'Invalid signature', 'status' => 403];
            }

            // 3. Normaliser le payload via le gateway
            $payload = $gateway->normalizeWebhookPayload($request);
            $token = $payload['token'];
            $statut = $payload['status'];
            $montantRecu = $this->normaliserMontant($payload['amount']);
            $transactionRef = $payload['transaction_ref'];

            if (! $token) {
                Log::error('❌ Token manquant dans webhook', ['payload' => $request->all()]);

                return ['error' => 'Missing token', 'status' => 400];
            }

            if (! $statut) {
                Log::error('❌ Statut manquant dans webhook', [
                    'token' => $token,
                    'payload' => $request->all(),
                ]);

                return ['error' => 'Missing status', 'status' => 400];
            }

            // 4. Transaction SQL uniquement : verrouiller, vérifier, mettre à jour les statuts,
            //    créer le payout et enregistrer les événements Outbox. Aucun effet externe ici.
            $sqlResult = DB::transaction(function () use ($token, $statut, $montantRecu, $transactionRef) {
                $transaction = Transaction::query()
                    ->where('gateway_token', $token)
                    ->with([
                        'paiement.bail.logement.propriete.proprietaire',
                        'subscription.plan',
                        'subscription.proprietaire',
                    ])
                    ->lockForUpdate()
                    ->first();

                if (! $transaction) {
                    Log::error("❌ Transaction introuvable pour le token {$token}");

                    return ['error' => 'Transaction introuvable', 'status' => 404];
                }

                // Idempotence : déjà traitée ?
                if ($transaction->statut !== PaymentStatus::PENDING) {
                    Log::info("⏭️ Transaction {$transaction->id} déjà traitée", ['statut' => $transaction->statut]);

                    return ['success' => true, 'already_processed' => true, 'transaction_id' => $transaction->id];
                }

                // Validation critique : le gateway de la transaction correspond bien au gateway configuré
                // (gateway_used peut être null pour les anciennes transactions créées avant ce verrou)
                if ($transaction->gateway_used !== null && $transaction->gateway_used !== $this->gatewayKey) {
                    Log::error("❌ Mismatch de gateway pour transaction {$transaction->id}", [
                        'transaction_gateway_used' => $transaction->gateway_used,
                        'gatewayKey' => $this->gatewayKey,
                        'token' => $token,
                    ]);

                    return ['error' => 'Gateway mismatch', 'status' => 400];
                }

                // Vérifier le montant si présent
                if ($montantRecu !== null && ! $this->montantsCorrespondent($transaction->montant, $montantRecu)) {
                    Log::error("❌ Montant incorrect pour la transaction {$transaction->id}", [
                        'attendu' => $this->normaliserMontant($transaction->montant),
                        'recu' => $montantRecu,
                        'token' => $token,
                    ]);

                    return ['error' => 'Invalid amount', 'status' => 400];
                }

                // Mettre à jour le statut de la transaction
                $transaction->update([
                    'statut' => PaymentStatus::VALID,
                    'date_transaction' => $transaction->date_transaction ?? now(),
                ]);

                // Traiter selon le type (opérations SQL uniquement)
                return match ($transaction->type) {
                    'rent_payment' => $this->processRentPaymentSql($transaction, $statut),
                    'subscription_payment' => $this->processSubscriptionSql($transaction, $statut, $transactionRef),
                    default => ['error' => 'Unknown transaction type', 'status' => 400],
                };
            }, 5);

            // 5. Si la transaction SQL a déjà été traitée (idempotence), répondre immédiatement
            if (isset($sqlResult['already_processed']) && $sqlResult['already_processed'] === true) {
                return ['success' => true, 'message' => 'Already processed', 'status' => 200];
            }

            // 6. Erreur SQL : répondre avec l'erreur
            if (isset($sqlResult['error'])) {
                return ['error' => $sqlResult['error'], 'status' => $sqlResult['status'] ?? 400];
            }

            // 7. Après le commit SQL : traiter les effets externes (Outbox)
            $transactionId = $sqlResult['transaction_id'] ?? null;

            if ($transactionId) {
                $this->processOutboxEvents($transactionId);
            }

            return ['success' => true, 'message' => 'Paiement traité', 'status' => 200];

        } catch (\Throwable $e) {
            Log::error('❌ Erreur inattendue dans WebhookService', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ['error' => 'Internal server error', 'status' => 500];
        }
    }

    /**
     * Opérations SQL uniquement pour un paiement de loyer.
     * Appelé à l'intérieur de DB::transaction. Aucun appel externe, aucun event dispatch.
     *
     * Retourne ['success' => true, 'transaction_id' => $id, 'context' => [...]]
     * ou ['error' => ..., 'status' => ...].
     */
    private function processRentPaymentSql(Transaction $transaction, string $statut): array
    {
        $paiement = $transaction->paiement;

        if (! $paiement) {
            return ['error' => 'Paiement introuvable', 'status' => 404];
        }

        switch ($statut) {
            case 'completed':
                $transaction->update([
                    'statut' => PaymentStatus::VALID,
                    'date_transaction' => $transaction->date_transaction ?? now(),
                ]);

                $paiement->update([
                    'statut' => PaymentStatus::PAYMENT_PAID,
                    'montant_paye' => $paiement->montant_attendu,
                    'montant_restant' => 0,
                ]);

                // Gestion du paiement de plusieurs mois d'avance (reliquat)
                $montantPayeTotal = (float) $transaction->montant;
                $reliquat = $montantPayeTotal - (float) $paiement->montant_attendu;

                if ($reliquat > 0 && $paiement->bail_id) {
                    $prochainsPaiements = Paiement::where('bail_id', $paiement->bail_id)
                        ->where('id', '!=', $paiement->id)
                        ->where('statut', '!=', 'payé')
                        ->orderBy('date_echeance', 'asc')
                        ->get();

                    foreach ($prochainsPaiements as $prochain) {
                        if ($reliquat >= (float) $prochain->montant_attendu) {
                            $prochain->update([
                                'statut' => PaymentStatus::PAYMENT_PAID,
                                'montant_paye' => $prochain->montant_attendu,
                                'montant_restant' => 0,
                            ]);
                            $reliquat -= (float) $prochain->montant_attendu;
                        } else {
                            break;
                        }
                    }
                }

                $bail = $paiement->bail;

                if (! $bail) {
                    return ['error' => 'Bail introuvable pour paiement ' . $paiement->id, 'status' => 404];
                }

                // Si paiement de signature : activer le bail et marquer le logement occupé
                if ($paiement->type === 'signature') {
                    $bail->update([
                        'statut' => PaymentStatus::BAIL_ACTIVE,
                        'date_activation' => now(),
                    ]);
                    $bail->logement->update(['statut_occupe' => 'occupe']);

                    // Générer les loyers mensuels (opérations SQL : création de lignes Paiement)
                    try {
                        $this->bailService->genererLoyersMensuels($bail);
                    } catch (\Exception $e) {
                        Log::error('⚠️ Génération des loyers mensuels échouée (bail quand même activé)', [
                            'bail_id' => $bail->id,
                            'erreur' => $e->getMessage(),
                        ]);
                    }

                    // Générer le PDF (écriture disque - effet externe, mis en Outbox)
                    $this->enregistrerEvenementOutbox(
                        $transaction->id,
                        'bail_pdf_generer',
                        ['bail_id' => $bail->id],
                        $transaction
                    );
                }

                // Créer le paiement Payout pour le propriétaire (protection d'unicité par période)
                $payout = $this->creerPayoutSiAbsent($bail, $paiement);

                // Enregistrer les événements Outbox pour traitement après commit
                $this->enregistrerEvenementOutbox(
                    $transaction->id,
                    'bail_signe',
                    ['bail_id' => $bail->id, 'paiement_id' => $paiement->id],
                    $transaction
                );

                $this->enregistrerEvenementOutbox(
                    $transaction->id,
                    'paiement_recu',
                    ['bail_id' => $bail->id, 'paiement_id' => $paiement->id, 'montant' => $paiement->montant_attendu],
                    $transaction
                );

                if ($payout) {
                    $this->enregistrerEvenementOutbox(
                        $transaction->id,
                        'payout_traiter',
                        ['payout_id' => $payout->id],
                        $transaction
                    );
                }

                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                    'context' => [
                        'bail_id' => $bail->id,
                        'paiement_id' => $paiement->id,
                        'payout_id' => $payout?->id,
                    ],
                ];

            case 'cancelled':
            case 'failed':
                $transaction->update(['statut' => PaymentStatus::FAILED]);

                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                    'context' => ['annule' => true],
                ];

            case 'pending':
                // Aucun changement, rester en attente
                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                    'context' => ['en_attente' => true],
                ];

            default:
                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                    'context' => ['statut_inconnu' => $statut],
                ];
        }
    }

    /**
     * Opérations SQL uniquement pour un abonnement.
     * Appelé à l'intérieur de DB::transaction. Aucun appel externe.
     */
    private function processSubscriptionSql(Transaction $transaction, string $statut, string $transactionRef): array
    {
        $subscription = $transaction->subscription;

        if (! $subscription) {
            return ['error' => 'Subscription introuvable', 'status' => 404];
        }

        if (! $subscription->plan) {
            return ['error' => 'Plan introuvable', 'status' => 404];
        }

        if (! $subscription->proprietaire) {
            return ['error' => 'Proprietaire introuvable', 'status' => 404];
        }

        switch ($statut) {
            case 'completed':
                $startedAt = now();
                $endsAt = $subscription->plan->billing_cycle === 'yearly'
                    ? $startedAt->copy()->addYear()
                    : $startedAt->copy()->addMonth();

                $transaction->update(['statut' => PaymentStatus::VALID]);

                $subscription->update([
                    'status' => 'active',
                    'transaction_ref' => $transactionRef,
                    'starts_at' => $startedAt,
                    'ends_at' => $endsAt,
                ]);

                $subscription->proprietaire->update([
                    'subscription_status' => 'active',
                    'plan' => $subscription->plan->tier,
                    'billing_cycle' => $subscription->plan->billing_cycle,
                    'subscription_ends_at' => $endsAt,
                ]);

                // Événement Outbox pour activation d'abonnement (notification après commit)
                $this->enregistrerEvenementOutbox(
                    $transaction->id,
                    'abonnement_active',
                    ['subscription_id' => $subscription->id, 'proprietaire_id' => $subscription->proprietaire_id],
                    $transaction
                );

                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                ];

            case 'cancelled':
            case 'failed':
                $transaction->update(['statut' => PaymentStatus::FAILED]);
                $subscription->update(['status' => 'cancelled']);

                if ($subscription->paiement) {
                    $subscription->paiement->update([
                        'statut' => PaymentStatus::PAYMENT_FAILED,
                    ]);
                }

                $subscription->proprietaire->update([
                    'subscription_status' => 'cancelled',
                ]);

                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                ];

            case 'pending':
                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                ];

            default:
                return [
                    'success' => true,
                    'transaction_id' => $transaction->id,
                ];
        }
    }

    /**
     * Traite les événements Outbox après le commit SQL.
     * Chaque événement est traité avec sa propre protection d'idempotence.
     * Un échec sur un événement n'empêche pas les autres d'être traités.
     */
    private function processOutboxEvents(int $transactionId): void
    {
        $events = PaymentOutbox::where('transaction_id', $transactionId)
            ->where('status', 'pending')
            ->get();

        foreach ($events as $event) {
            try {
                switch ($event->event_type) {
                    case 'bail_signe':
                        $bailId = $event->payload['bail_id'] ?? null;
                        if ($bailId) {
                            $bail = \App\Models\Bail::find($bailId);
                            if ($bail) {
                                event(new BailSigne($bail));
                            }
                        }
                        break;

                    case 'paiement_recu':
                        $bailId = $event->payload['bail_id'] ?? null;
                        $paiementId = $event->payload['paiement_id'] ?? null;
                        if ($bailId && $paiementId) {
                            $bail = \App\Models\Bail::find($bailId);
                            $paiement = \App\Models\Paiement::find($paiementId);
                            if ($bail && $paiement) {
                                app(NotificationService::class)->sendPaymentReceivedNotification($bail, $paiement);
                            }
                        }
                        break;

                    case 'payout_traiter':
                        $payoutId = $event->payload['payout_id'] ?? null;
                        if ($payoutId) {
                            $payout = \App\Models\Payout::find($payoutId);
                            if ($payout) {
                                $this->payoutProcessorService->processPayout($payout);
                            }
                        }
                        break;

                    case 'bail_pdf_generer':
                        $bailId = $event->payload['bail_id'] ?? null;
                        if ($bailId) {
                            $bail = \App\Models\Bail::find($bailId);
                            if ($bail) {
                                try {
                                    $this->bailService->genererEtStockerPdf($bail);
                                } catch (\Exception $e) {
                                    Log::error('Génération PDF échouée post-commit', [
                                        'bail_id' => $bail->id,
                                        'erreur' => $e->getMessage(),
                                    ]);
                                }
                            }
                        }
                        break;

                    case 'abonnement_active':
                        // Notification d'activation d'abonnement (à implémenter si nécessaire)
                        break;
                }

                $event->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                ]);
            } catch (\Exception $e) {
                $event->increment('attempts');
                $event->update([
                    'failed_at' => now(),
                    'last_error' => $e->getMessage(),
                ]);

                Log::warning("Échec traitement événement Outbox {$event->id} ({$event->event_type})", [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Enregistre un événement dans la table Outbox pour traitement après commit SQL.
     */
    private function enregistrerEvenementOutbox(
        int $transactionId,
        string $eventType,
        array $payload = [],
        ?Transaction $transaction = null
    ): void {
        PaymentOutbox::create([
            'event_type' => $eventType,
            'transaction_id' => $transactionId,
            'payout_id' => $payload['payout_id'] ?? null,
            'payload' => $payload,
            'status' => 'pending',
            'max_attempts' => 5,
            'available_at' => now(),
        ]);
    }

    /**
     * Crée un Payout pour le propriétaire si aucun n'existe déjà pour la période donnée.
     * Protection d'unicité : pas de double création pour la même période propriétaire.
     *
     * Retourne le Payout créé ou null, ou le Payout existant.
     */
    private function creerPayoutSiAbsent(\App\Models\Bail $bail, \App\Models\Paiement $paiement): ?\App\Models\Payout
    {
        $proprietaire = $bail->logement->propriete->proprietaire;

        $paymentDate = $paiement->date_paiement ?? now();
        $periodStart = $paymentDate->copy()->startOfMonth();
        $periodEnd = $paymentDate->copy()->endOfMonth();

        // Vérifier qu'aucun payout n'existe déjà pour cette période (tous statuts)
        $existing = $proprietaire->payouts()
            ->where('period_start', $periodStart->toDateString())
            ->where('period_end', $periodEnd->toDateString())
            ->first();

        if ($existing) {
            return $existing;
        }

        // Calculer les gains
        try {
            $earnings = $this->landlordEarningsService->calculateEarnings(
                $proprietaire,
                $periodStart,
                $periodEnd
            );
        } catch (\Exception $e) {
            Log::warning("Impossible de calculer les gains pour le payout", [
                'proprietaire_id' => $proprietaire->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if ($earnings === null) {
            return null;
        }

        // Créer le payout avec une référence unique idempotente
        $reference = 'PAYOUT-' . $proprietaire->id . '-' . $periodStart->format('Ymd') . '-' . $periodEnd->format('Ymd') . '-' . strtoupper(substr(uniqid(), -6));

        return \App\Models\Payout::create([
            'proprietaire_id' => $proprietaire->id,
            'gross_amount' => $earnings['gross_amount'],
            'luwaas_commission' => $earnings['luwaas_commission'],
            'payin_fee_absorbed' => $earnings['payin_fee_absorbed'],
            'payout_fee_absorbed' => $earnings['payout_fee_absorbed'],
            'net_amount_to_owner' => $earnings['net_amount_to_owner'],
            'luwaas_net_benefit' => $earnings['luwaas_net_benefit'],
            'payout_method_id' => $earnings['default_payout_method']?->id ?? null,
            'status' => PaymentStatus::PAYOUT_PENDING,
            'reference' => $reference,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);
    }

    // ════════════════════════════════════════════════════
    // HELPERS
    // ═══════════════════════════════════════════════════

    private function normaliserMontant(?string $montant): ?string
    {
        if ($montant === null) {
            return null;
        }

        return number_format((float) $montant, 2, '.', '');
    }

    private function montantsCorrespondent(string $montantBase, string $montantRecu): bool
    {
        return $this->normaliserMontant($montantBase) === $this->normaliserMontant($montantRecu);
    }
}
