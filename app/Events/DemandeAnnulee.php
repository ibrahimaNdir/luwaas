<?php

namespace App\Events;

use App\Models\Demande;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DemandeAnnulee
{
    use Dispatchable, SerializesModels;

    public $demande;

    public $ancienStatus;

    /**
     * Quand une demande de logement est annulée par le locataire
     */
    public function __construct(Demande $demande, string $ancienStatus)
    {
        $this->demande = $demande;
        $this->ancienStatus = $ancienStatus;
    }
}
