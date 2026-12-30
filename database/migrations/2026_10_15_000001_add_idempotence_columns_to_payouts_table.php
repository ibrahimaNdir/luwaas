<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajoute des colonnes d'idempotence et de reprise sur les payouts.
     *
     * - external_reference : référence unique du versement chez le gateway (idempotence externe)
     * - retry_count : nombre de tentatives de versement
     * - failed_at : timestamp du dernier échec
     */
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->string('external_reference')->nullable()->unique()->index();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('retry_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropUnique(['external_reference']);
            $table->dropColumn(['external_reference', 'retry_count', 'failed_at', 'retry_at']);
        });
    }
};
