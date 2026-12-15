<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Proprietaire;
use App\Models\Subscription;
use Illuminate\Http\Request;

class AdminSubscriptionController extends Controller
{
    /**
     * Liste tous les abonnements
     */
    public function index(Request $request)
    {
        $subscriptions = Subscription::with([
            'proprietaire.user',
            'plan',
        ])
            ->when($request->status, function ($query, $status) {
                // active, trial, expired, cancelled
                $query->where('status', $status);
            })
            ->when($request->plan_id, function ($query, $planId) {
                $query->where('plan_id', $planId);
            })
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 15);

        return response()->json([
            'success' => true,
            'data' => $subscriptions,
        ]);
    }

    /**
     * Liste tous les plans disponibles
     */
    public function plans()
    {
        $plans = Plan::withCount('subscriptions')
            ->get()
            ->map(function ($plan) {
                $plan->abonnes_actifs = $plan->subscriptions()
                    ->where('status', 'active')
                    ->count();

                return $plan;
            });

        return response()->json([
            'success' => true,
            'data' => $plans,
        ]);
    }

    /**
     * Créer un nouveau plan
     */
    public function store(Request $request)
    {
        $request->validate([
            'slug' => 'required|string|unique:plans,slug',
            'name' => 'required|string',
            'tier' => 'required|string',
            'billing_cycle' => 'nullable|string',
            'price_xof' => 'required|numeric',
            'publications_max' => 'nullable|integer',
            'is_active' => 'sometimes|boolean',
            'features' => 'sometimes|array',
        ]);

        $plan = Plan::create($request->only([
            'slug',
            'name',
            'tier',
            'billing_cycle',
            'price_xof',
            'publications_max',
            'is_active',
            'features',
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Plan créé avec succès.',
            'data' => $plan,
        ], 201);
    }

    /**
     * Modifier un plan existant
     */
    public function update(Request $request, string $id)
    {
        $plan = Plan::findOrFail($id);

        $request->validate([
            'name' => 'sometimes|string',
            'tier' => 'sometimes|string',
            'billing_cycle' => 'sometimes|nullable|string',
            'price_xof' => 'sometimes|numeric',
            'publications_max' => 'sometimes|integer',
            'is_active' => 'sometimes|boolean',
            'features' => 'sometimes|array',
        ]);

        $plan->update($request->only([
            'name',
            'tier',
            'billing_cycle',
            'price_xof',
            'publications_max',
            'is_active',
            'features',
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Plan modifié avec succès.',
            'data' => $plan,
        ]);
    }

    /**
     * Activer / désactiver un plan
     */
    public function toggle(string $id)
    {
        $plan = Plan::findOrFail($id);

        $plan->update([
            'is_active' => ! $plan->is_active,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Plan '.($plan->is_active ? 'activé' : 'désactivé').' avec succès.',
        ]);
    }

    /**
     * Changer le plan d'un propriétaire (offrir upgrade/downgrade)
     */
    public function changePlan(Request $request, string $proprietaireId)
    {
        $request->validate([
            'plan_id' => 'required|exists:plans,id',
        ]);

        $proprietaire = Proprietaire::findOrFail($proprietaireId);
        $plan = Plan::findOrFail($request->plan_id);

        // Annule l'abonnement actif en cours
        $proprietaire->subscriptions()
            ->where('status', 'active')
            ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        // Crée le nouvel abonnement
        $isFreePlan = $plan->tier === 'free';

        $subscription = $proprietaire->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => $isFreePlan ? 'free_trial' : 'active',
            'amount' => $plan->price_xof, // ✅ obligatoire
            'starts_at' => now(),
            'ends_at' => $isFreePlan
                ? null
                : ($plan->billing_cycle === 'yearly'
                    ? now()->addYear()
                    : now()->addMonth()), // ✅ respecte le cycle
        ]);

        // Met à jour le propriétaire
        $proprietaire->update([
            'plan' => $plan->tier,
            'billing_cycle' => $isFreePlan ? null : $plan->billing_cycle,
            'subscription_status' => $isFreePlan ? 'free_trial' : 'active',
            'subscription_ends_at' => $isFreePlan ? null : ($plan->billing_cycle === 'yearly'
                ? now()->addYear()
                : now()->addMonth()),
            'trial_ends_at' => $isFreePlan ? null : $proprietaire->trial_ends_at,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Plan changé vers {$plan->tier} avec succès.",
            'data' => $subscription,
        ]);
    }

    /**
     * Annuler l'abonnement d'un propriétaire
     */
    public function cancel(string $proprietaireId)
    {
        $proprietaire = Proprietaire::findOrFail($proprietaireId);

        $proprietaire->subscriptions()
            ->where('status', 'active')
            ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $proprietaire->update([
            'subscription_status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Abonnement annulé avec succès.',
        ]);
    }
}
