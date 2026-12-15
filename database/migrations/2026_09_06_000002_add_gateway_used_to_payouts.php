<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payouts', 'payin_gateway_used')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->string('payin_gateway_used', 50)
                    ->after('payout_fee_absorbed')
                    ->default('paydunya');
                $table->string('payout_gateway_used', 50)
                    ->after('payin_gateway_used')
                    ->default('paydunya');
                $table->decimal('payin_fee_rate_applied', 5, 4)
                    ->after('payout_gateway_used')
                    ->default(0);
                $table->decimal('payout_fee_rate_applied', 5, 4)
                    ->after('payin_fee_rate_applied')
                    ->default(0);
                $table->decimal('luwaas_commission_rate_applied', 5, 4)
                    ->after('payout_fee_rate_applied')
                    ->default(0.0600);
            });

            // Set default values for existing rows
            DB::table('payouts')->update([
                'payin_gateway_used' => 'paydunya',
                'payout_gateway_used' => 'paydunya',
                'payin_fee_rate_applied' => 0,
                'payout_fee_rate_applied' => 0,
                'luwaas_commission_rate_applied' => 0.0600,
            ]);

            // Add indexes
            Schema::table('payouts', function (Blueprint $table) {
                $table->index('payin_gateway_used');
                $table->index('payout_gateway_used');
            });
        }
    }

    public function down(): void
    {
        // Drop indexes
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropIndex(['payin_gateway_used']);
            $table->dropIndex(['payout_gateway_used']);
        });

        // Drop columns
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn([
                'luwaas_commission_rate_applied',
                'payout_fee_rate_applied',
                'payin_fee_rate_applied',
                'payout_gateway_used',
                'payin_gateway_used',
            ]);
        });
    }
};
