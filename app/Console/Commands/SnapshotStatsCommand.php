<?php

namespace App\Console\Commands;

use App\Models\Proprietaire;
use App\Services\StatistiqueMensuelleService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SnapshotStatsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'luwaas:snapshot-stats {--periode= : Month to snapshot in YYYY-MM format (default: previous month)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Snapshot mensuel des statistiques du propriétaire (idempotent)';

    /**
     * Execute the console command.
     */
    public function handle(StatistiqueMensuelleService $service): int
    {
        $periodeParam = $this->option('periode');

        if ($periodeParam) {
            $date = Carbon::createFromFormat('Y-m', $periodeParam)->startOfDay();
        } else {
            // previous month
            $date = Carbon::now()->subMonth()->startOfDay();
        }

        $debut = $date->copy()->startOfDay();
        $fin = $date->copy()->endOfMonth();

        $this->line("Snapshot pour la période {$debut->format('Y-m')} à {$fin->format('Y-m')}");

        $chunkSize = 200;
        Proprietaire::chunk($chunkSize, function ($proprietaires) use ($service, $debut, $fin) {
            foreach ($proprietaires as $proprietaire) {
                try {
                    $stats = $service->compute($proprietaire->id, $debut->copy(), $fin->copy());

                    foreach ($stats as $metrique => $valeur) {
                        DB::table('statistique_mensuelles')
                            ->updateOrInsert(
                                [
                                    'proprietaire_id' => $proprietaire->id,
                                    'periode' => $debut->toDateString(),
                                    'metrique' => $metrique,
                                ],
                                [
                                    'valeur' => $valeur,
                                    'updated_at' => now(),
                                ]
                            );
                    }
                } catch (\Throwable $e) {
                    // Log error but continue with other proprietaires
                    Log::error("Erreur snapshot pour propriétaire {$proprietaire->id}: {$e->getMessage()}");
                }
            }
        });

        $this->info('Snapshot terminé.');

        return Command::SUCCESS;
    }
}
