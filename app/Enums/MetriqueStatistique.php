<?php

namespace App\Enums;

enum MetriqueStatistique: string
{
    case NB_PROPRIETES = 'nb_proprietes';
    case NB_LOGEMENTS = 'nb_logements';
    case NB_LOGEMENTS_OCCUPES = 'nb_logements_occupe';
    case NB_LOGEMENTS_DISPONIBLES = 'nb_logements_disponible';
    case TAUX_OCCUPATION = 'taux_occupation';
    case NB_BAUX_ACTIFS = 'nb_baux_actifs';
    case DEMANDES_EN_ATTENTE = 'demandes_en_attente';
    case REVENUS_RECUS = 'revenus_recus';
    // Note: paiements_attendus is not a metric we store (status current)
    // but we can keep as flux
    case PAIEMENTS_ATTENDUS = 'paiements_attendus';
    case PAIEMENTS_EN_RETARD = 'paiements_en_retard';
    // we also have taux_recouvrement
    case TAUX_RECOUVREMENT = 'taux_recouvrement';
    case LOYERS_MANUELS = 'loyers_manuels';

    public function libelle(): string
    {
        return match ($this) {
            self::NB_PROPRIETES => 'Nombre de propriétés',
            self::NB_LOGEMENTS => 'Nombre de logements',
            self::NB_LOGEMENTS_OCCUPES => 'Nombre de logements occupés',
            self::NB_LOGEMENTS_DISPONIBLES => 'Nombre de logements disponibles',
            self::TAUX_OCCUPATION => 'Taux d’occupation',
            self::NB_BAUX_ACTIFS => 'Nombre de baux actifs',
            self::DEMANDES_EN_ATTENTE => 'Nombre de demandes en attente',
            self::REVENUS_RECUS => 'Revenus recus',
            self::PAIEMENTS_ATTENDUS => 'Paiements attendus',
            self::PAIEMENTS_EN_RETARD => 'Paiements en retard',
            self::TAUX_RECOUVREMENT => 'Taux de recouvrement',
            self::LOYERS_MANUELS => 'Loyers manuels du mois',
        };
    }

    public function type(): string
    {
        return match ($this) {
            self::NB_PROPRIETES, self::NB_LOGEMENTS, self::NB_LOGEMENTS_OCCUPES,
            self::NB_LOGEMENTS_DISPONIBLES, self::NB_BAUX_ACTIFS,
            self::DEMANDES_EN_ATTENTE, self::PAIEMENTS_ATTENTUS,
            self::PAIEMENTS_EN_RETARD, self::LOYERS_MANUELS => 'etat',
            self::TAUX_OCCUPATION, self::TAUX_RECOUVREMENT => 'flux',
        };
    }

    public function unite(): string
    {
        return match ($this) {
            self::NB_PROPRIETES, self::NB_LOGEMENTS, self::NB_LOGEMENTS_OCCUPES,
            self::NB_LOGEMENTS_DISPONIBLES, self::NB_BAUX_ACTIFS,
            self::DEMANDES_EN_ATTENTE, self::PAIEMENTS_ATTENTUS,
            self::PAIEMENTS_EN_RETARD, self::LOYERS_MANUELS => 'compteur',
            self::TAUX_OCCUPATION, self::TAUX_RECOUVREMENT => 'pourcent',
        };
    }

    public function hausseEstBonne(): ?bool
    {
        return match ($this) {
            self::NB_PROPRIETES, self::NB_LOGEMENTS, self::NB_LOGEMENTS_OCCUPES,
            self::NB_LOGEMENTS_DISPONIBLES, self::NB_BAUX_ACTIFS,
            self::DEMANDES_EN_ATTENTE, self::LOYERS_MANUELS => true,
            self::REVENUS_RECUS, self::PAIEMENTS_ATTENTUS,
            self::PAIEMENTS_EN_RETARD => false, // hausse = mauvaise (plus d’impayés/retards)
            self::TAUX_OCCUPATION => true,
            self::TAUX_RECOUVREMENT => false, // hausse = mauvais recouvrement => moins bon
        };
    }
}
