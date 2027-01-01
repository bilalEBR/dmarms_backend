<?php

namespace App\Foundation\Notifications;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $limit = max(1, min((int) $request->query('limit', 50), 100));

        $items = DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->event_id,
                'db_id' => (int) $row->id,
                'event_id' => (string) $row->event_id,
                'user_id' => (int) $row->user_id,
                'tenant_id' => $row->tenant_id ? (int) $row->tenant_id : null,
                'plant_id' => $row->plant_id ? (int) $row->plant_id : null,
                'work_order_id' => $row->work_order_id ? (int) $row->work_order_id : null,
                'category' => (string) $row->category,
                'action' => $row->action,
                'title' => (string) $row->title,
                'message' => (string) $row->message,
                'reference' => $row->reference,
                'status' => $row->status,
                'href' => $row->href,
                'created_at' => (string) $row->created_at,
                'read' => $row->read_at !== null,
            ]);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function markRead(Request $request, string $eventId): JsonResponse
    {
        DB::table('user_notifications')
            ->where('user_id', $request->user()->id)
            ->where('event_id', $eventId)
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['status' => 'success']);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        DB::table('user_notifications')
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['status' => 'success']);
    }

    public function storeDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', 'in:web,android,ios'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $now = now();

        // Upsert by unique token so signing in as a different user on the same
        // browser/phone immediately rebinds the token and stops cross-user leaks.
        DB::table('user_device_tokens')->updateOrInsert(
            ['token' => $validated['token']],
            [
                'user_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'plant_id' => $user->plant_id,
                'platform' => $validated['platform'] ?? 'web',
                'device_label' => $validated['device_label'] ?? null,
                'last_seen_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ],
        );

        return response()->json(['status' => 'success']);
    }

    public function destroyDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ]);

        DB::table('user_device_tokens')
            ->where('token', $validated['token'])
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['status' => 'success']);
    }
}

