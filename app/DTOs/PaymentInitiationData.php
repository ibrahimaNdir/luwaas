<?php

namespace App\DTOs;

/**
 * Données nécessaires pour initier un paiement chez un agrégateur.
 *
 * Ce DTO transporte exclusivement les informations métier nécessaires à l'initiation.
 * Il ne contient aucune donnée HTTP brute (Request, headers, etc.) afin de
 * découpler le contrôleur et le service des détails de transport HTTP.
 *
 * Les champs individuels peuvent être null lorsque le prestataire de paiement
 * ne les requiert pas (ex: numéro de téléphone pour certains parcours QR).
 */
class PaymentInitiationData
{
    public function __construct(
        /** Montant à payer en FCFA */
        public readonly float $amount,
        /** Devise (ex: "XOF") */
        public readonly string $currency,
        /** Référence Luwaas de la transaction ou de l'abonnement concerné */
        public readonly string $reference,
        /** Identifiant interne Luwaas du paiement ou de l'abonnement */
        public readonly int $contextId,
        /** Type de contexte ('rent_payment' ou 'subscription_payment') */
        public readonly string $contextType,
        /** Opérateur mobile money sélectionné (wave, orange_money, free_money...) */
        public readonly string $operator,
        /** Parcours de paiement demandé (phone_push, qr_checkout, hosted_checkout, mobile_deeplink) */
        public readonly string $journey,
        /** Numéro de téléphone du payeur, nullable selon les exigences du prestataire */
        public readonly ?string $phone,
        /** Données de contexte additionnelles à transmettre au prestataire */
        public readonly array $context = [],
    ) {}

    /**
     * Indique si un numéro de téléphone est présent et non vide.
     */
    public function hasPhone(): bool
    {
        return isset($this->phone) && trim((string) $this->phone) !== '';
    }
}
