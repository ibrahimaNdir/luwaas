<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentOutbox extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_type',
        'transaction_id',
        'payout_id',
        'payload',
        'status',
        'attempts',
        'max_attempts',
        'available_at',
        'processed_at',
        'failed_at',
        'last_error',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'available_at' => 'datetime',
        'processed_at' => 'datetime',
        'failed_at' => 'datetime',
        'payload' => 'array',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function payout()
    {
        return $this->belongsTo(Payout::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending')
            ->where('attempts', '<', $query->getModel()->max_attempts)
            ->where(function ($q) {
                $q->whereNull('available_at')
                    ->orWhere('available_at', '<=', now());
            });
    }
}
