<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validation pour l'initiation d'un abonnement propriétaire (PayDunya / Bictorys).
 */
class InitiateAbonnementRequest extends FormRequest
{
    /**
     * Détermine si l'utilisateur est autorisé à initier un abonnement.
     */
    public function authorize(): bool
    {
        return $this->user()?->proprietaire !== null;
    }

    /**
     * Règles de validation strictes.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plan_id' => 'required|exists:plans,id',
            'operateur' => 'required|in:'.implode(',', config('luwaas.payment_methods.mobile_money', [])),
            'telephone' => 'nullable|string|max:20',
        ];
    }

    /**
     * Messages d'erreur personnalisés en français.
     */
    public function messages(): array
    {
        return [
            'plan_id.required' => 'Le plan est obligatoire.',
            'plan_id.exists' => 'Le plan sélectionné est invalide.',
            'operateur.required' => 'L\'opérateur de paiement est obligatoire.',
            'operateur.in' => 'L\'opérateur sélectionné n\'est pas pris en charge.',
            'telephone.max' => 'Le numéro de téléphone ne doit pas dépasser 20 caractères.',
        ];
    }
}
