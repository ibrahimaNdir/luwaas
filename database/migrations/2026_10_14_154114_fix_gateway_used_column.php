<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Update existing null values to 'paydunya'
        DB::table('transactions')->whereNull('gateway_used')->update(['gateway_used' => 'paydunya']);

        // Alter column to set default and not null
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('gateway_used', 50)
                ->default('paydunya')
                ->change();
            $table->string('gateway_used', 50)
                ->default('paydunya')
                ->nullable(false)
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Revert to previous state: string, nullable, no default (as per 2026_08_12_000002)
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('gateway_used')
                ->nullable()
                ->change();
        });
    }
};
