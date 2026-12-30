<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite ne supporte pas ALTER COLUMN pour modifier un enum.
        // On recrée la table avec la nouvelle valeur 'renewed'.
        Schema::create('subscriptions_new', function (Blueprint $table) {
            $table->id();

            $table->foreignId('proprietaire_id')
                ->constrained('proprietaires')
                ->onDelete('cascade');

            $table->foreignId('plan_id')
                ->constrained('plans')
                ->onDelete('restrict');

            $table->enum('status', [
                'pending',
                'active',
                'cancelled',
                'expired',
                'free_trial',
                'renewed',
            ])->default('pending');

            $table->enum('payment_gateway', [
                'paydunya',
                'bictorys',
            ])->default('paydunya');

            $table->enum('payment_method', [
                'wave',
                'orange_money',
                'free_money',
                'card',
            ])->nullable();

            $table->string('paydunya_token')->nullable()->unique();
            $table->string('transaction_ref')->nullable();
            $table->decimal('amount', 10, 2);

            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();
        });

        DB::statement('INSERT INTO subscriptions_new SELECT * FROM subscriptions');

        Schema::drop('subscriptions');
        Schema::rename('subscriptions_new', 'subscriptions');
    }

    public function down(): void
    {
        Schema::create('subscriptions_old', function (Blueprint $table) {
            $table->id();

            $table->foreignId('proprietaire_id')
                ->constrained('proprietaires')
                ->onDelete('cascade');

            $table->foreignId('plan_id')
                ->constrained('plans')
                ->onDelete('restrict');

            $table->enum('status', [
                'pending',
                'active',
                'cancelled',
                'expired',
                'free_trial',
            ])->default('pending');

            $table->enum('payment_gateway', [
                'paydunya',
                'bictorys',
            ])->default('paydunya');

            $table->enum('payment_method', [
                'wave',
                'orange_money',
                'free_money',
                'card',
            ])->nullable();

            $table->string('paydunya_token')->nullable()->unique();
            $table->string('transaction_ref')->nullable();
            $table->decimal('amount', 10, 2);

            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();
        });

        DB::statement("INSERT INTO subscriptions_old SELECT * FROM subscriptions WHERE status != 'renewed'");

        Schema::drop('subscriptions');
        Schema::rename('subscriptions_old', 'subscriptions');
    }
};
