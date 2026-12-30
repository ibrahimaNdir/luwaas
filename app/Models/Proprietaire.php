<?php

namespace App\Models;

use App\Traits\Subscribable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Proprietaire extends Model
{
    use HasFactory   , Subscribable;

    /**
     * @property string|null $subscription_status
     * @property string|null $plan
     * @property string|null $billing_cycle
     * @property Carbon|null $subscription_ends_at
     * @property Carbon|null $cancelled_at
     */
    protected $fillable = [
        'user_id',
        'proprietaire_id',
        'is_actif',
        'subscription_status',        //
        'subscription_ends_at',       //
        'plan',                       //
        'billing_cycle',              //
        'cancelled_at',               //
        'payout_channel',
        'payout_phone',
        'payout_channel_preference',
    ];

    protected $casts = [
        'is_actif' => 'boolean',
        'cni' => 'encrypted',
        'subscription_ends_at' => 'datetime', // ✅ obligatoire pour isPast()
        'cancelled_at' => 'datetime', // ✅ ajout

        // 🔒 Données sensibles chiffrées en base
        'payout_phone' => 'encrypted',
    ];

    // ─── Relations ───────────────────────────

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function proprietes()
    {
        return $this->hasMany(Propriete::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class); // ✅ ajout
    }

    public function activeSubscription()
    {
        return $this->hasOne(Subscription::class)
            ->where('status', 'active')
            ->latest();                     // ✅ ajout
    }

    public function logements()
    {
        return $this->hasManyThrough(
            Logement::class,   // Model final
            Propriete::class,  // Model intermédiaire
            'proprietaire_id', // FK sur proprietes
            'propriete_id',    // FK sur logements
        );
    }

    public function locataires()
    {
        return $this->hasManyThrough(
            Locataire::class,
            Bail::class,
            'proprietaire_id',
            'id',
            'id',
            'locataire_id'
        );
    }

    public function payoutMethods()
    {
        return $this->hasMany(PayoutMethod::class);
    }

    public function payouts()
    {
        return $this->hasMany(Payout::class);
    }
}
