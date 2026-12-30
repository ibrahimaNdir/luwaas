<?php

namespace App\DTOs;

/**
 * Réponse normalisée d'un agrégateur de paiement après une initiation.
 *
 * Chaque champ est optionnel : un agrégateur ne fournit que ce qu'il supporte
 * réellement (QR code natif, deep link, simple URL de paiement, etc.).
 *
 * Le DTO permet au frontend de consommer un format indépendant de l'agrégateur
 * sous-jacent (PayDunya, Bictorys, ou tout autre agrégateur ajouté ultérieurement).
 */
class PaymentResponseDTO
{
    public function __construct(
        /** Référence Luwaas de la transaction ou de l'abonnement */
        public readonly string $transactionReference,
        /** Référence interne du prestataire de paiement, si fournie */
        public readonly ?string $providerReference,
        /** Statut de la session (pending, completed, failed, cancelled) */
        public readonly string $status,
        /** URL de paiement (checkout) si disponible */
        public readonly ?string $checkoutUrl,
        /** Deep link vers l'application Mobile Money si disponible */
        public readonly ?string $deepLink,
        /** Données à encoder dans un QR code, si le prestataire en fournit une */
        public readonly ?string $qrCodeData,
        /** Type de QR code (ex: 'url', 'payload_natif') ou null */
        public readonly ?string $qrCodeType,
        /** Indique si un numéro de téléphone est requis par le prestataire */
        public readonly bool $phoneRequired,
        /** Date d'expiration de la session de paiement */
        public readonly ?\DateTimeInterface $expiresAt,
        /** Instructions complémentaires pour l'utilisateur final */
        public readonly ?string $instructions,
        /** Données brutes du prestataire (à des fins de débogage uniquement, non exposées au frontend sans filtrage) */
        public readonly array $raw = [],
    ) {}

    /**
     * Indique si le prestataire fournit un vrai QR code (données natives),
     * distinct d'une simple URL de checkout qu'il faudrait encoder côté client.
     */
    public function hasNativeQrCode(): bool
    {
        return isset($this->qrCodeData) && trim((string) $this->qrCodeData) !== '';
    }

    /**
     * Indique si une URL de paiement est disponible (directement ou via QR).
     */
    public function hasPaymentUrl(): bool
    {
        return isset($this->checkoutUrl) && trim((string) $this->checkoutUrl) !== '';
    }

    /**
     * Convertit le DTO en tableau JSON-safe pour le frontend.
     * Les champs internes sensibles (raw) sont exclus.
     */
    public function toArray(): array
    {
        return [
            'transaction_reference' => $this->transactionReference,
            'provider_reference' => $this->providerReference,
            'status' => $this->status,
            'checkout_url' => $this->checkoutUrl,
            'deep_link' => $this->deepLink,
            'qr_code_data' => $this->qrCodeData,
            'qr_code_type' => $this->qrCodeType,
            'phone_required' => $this->phoneRequired,
            'expires_at' => $this->expiresAt?->format('Y-m-d\TH:i:sP'),
            'instructions' => $this->instructions,
            'has_native_qr_code' => $this->hasNativeQrCode(),
            'has_payment_url' => $this->hasPaymentUrl(),
        ];
    }
}
