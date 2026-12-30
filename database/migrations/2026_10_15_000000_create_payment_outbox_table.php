<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Table Outbox pour les événements de paiement externes.
     *
     * Permet de séparer les opérations SQL (transactionnel) des effets externes
     * (notifications, événements métier, appels versement gateway) afin qu'un
     * retry SQL ne répète jamais ces effets externes.
     */
    public function up(): void
    {
        Schema::create('payment_outboxes', function (Blueprint $table) {
            $table->id();
            $table->string('event_type')->index(); // bail_signe, paiement_recu, payout_traite, etc.
            $table->unsignedBigInteger('transaction_id')->nullable()->index();
            $table->unsignedBigInteger('payout_id')->nullable()->index();
            $table->text('payload')->nullable(); // Données de l'événement en JSON
            $table->string('status')->default('pending')->index(); // pending, processed, failed
            $table->integer('attempts')->default(0);
            $table->integer('max_attempts')->default(5);
            $table->timestamp('available_at')->useCurrent(); // Quand l'événement peut être traité
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_outbox');
    }
};
