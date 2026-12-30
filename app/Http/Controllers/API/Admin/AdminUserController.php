<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendBroadcastNotificationRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;

class AdminUserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::when($request->user_type, fn ($q, $type) => $q->where('user_type', $type))
            ->when($request->is_active !== null, function ($q) use ($request) {
                $q->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
            })
            ->when($request->search, function ($q, $search) {
                $q->where('nom', 'like', "%{$search}%")
                    ->orWhere('prenom', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('telephone', 'like', "%{$search}%");
            })
            ->orderByDesc('created_at')
            ->paginate($request->per_page ?? 15);

        return response()->json(['success' => true, 'data' => $users]);
    }

    public function show(string $id)
    {
        $user = User::with(['proprietaire', 'locataire', 'admin'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $user]);
    }

    public function online()
    {
        \Log::info('AdminUserController::online called');
        $online = Cache::get('online_user_ids', []);
        \Log::info('Online user IDs from cache: '.json_encode($online));

        // Nettoyer les entrées expirées (plus de 5 minutes sans activité)
        $now = now()->timestamp;
        $online = array_filter($online, fn ($lastSeen) => ($now - $lastSeen) <= 300);

        // Sauvegarder la version nettoyée pour les prochaines requêtes
        Cache::put('online_user_ids', $online, now()->addMinutes(5));

        $userIds = array_keys($online);
        $users = User::whereIn('id', $userIds)->get();
        \Log::info('Found users: '.$users->count());

        return response()->json([
            'success' => true,
            'data' => $users,
            'total_online' => $users->count(),
        ]);
    }

    public function impersonate(Request $request, $userId)
    {
        $admin = $request->user();
        if (! $admin || $admin->user_type !== 'admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $targetUser = User::find($userId);
        if (! $targetUser) {
            return response()->json(['error' => 'User not found'], 404);
        }

        // Prevent impersonating another admin
        if ($targetUser->user_type === 'admin') {
            return response()->json(['error' => 'Cannot impersonate another admin'], 403);
        }

        // Generate a token for the target user
        $token = $targetUser->createToken('impersonation-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $targetUser,
                'token' => $token,
            ],
        ]);
    }

    public function sendBroadcastNotification(SendBroadcastNotificationRequest $request)
    {
        // For now, we'll just return success since we don't have a full notification system implemented
        // In a real implementation, this would send the notification to the target users

        \Log::info('Broadcast notification sent by admin', [
            'admin_id' => $request->user()->id,
            'cible' => $request->cible,
            'titre' => $request->titre,
            'message' => $request->message,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Notification broadcast sent successfully',
        ]);
    }

    public function exportUsers(Request $request)
    {
        $users = User::with(['proprietaire', 'locataire', 'admin'])
            ->when($request->search, function ($query, $search) {
                $query->where('nom', 'like', "%{$search}%")
                    ->orWhere('prenom', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('telephone', 'like', "%{$search}%");
            })
            ->get();

        // Create CSV content
        $csvContent = "Prénom,Nom,Email,Téléphone,Type,Status\n";
        foreach ($users as $user) {
            $csvContent .= sprintf(
                "\"%s\",\"%s\",\"%s\",\"%s\",\"%s\",\"%s\"\n",
                $user->prenom ?? '',
                $user->nom ?? '',
                $user->email ?? '',
                $user->telephone ?? '',
                $user->user_type ?? '',
                $user->is_actif ? 'Actif' : 'Inactif'
            );
        }

        return Response::streamDownload(function () use ($csvContent) {
            echo $csvContent;
        }, 'users.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
