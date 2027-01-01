<?php

namespace App\Foundation\Notifications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Single entry point for persistent DB notifications + deduplicated FCM pushes.
 * Call alongside existing Reverb broadcasts (NEVER replaces Reverb).
 */
class NotificationDispatcher
{
    /**
     * @param  array<int>  $userIds
     * @param  array<string, mixed>  $meta
     */
    public static function dispatch(
        array $userIds,
        string $category,
        string $title,
        string $message,
        ?string $eventId = null,
        ?int $tenantId = null,
        ?int $plantId = null,
        ?int $workOrderId = null,
        ?string $action = null,
        ?string $reference = null,
        ?string $status = null,
        ?string $href = null,
        array $meta = [],
    ): string {
        $eventId = $eventId ?: (string) Str::uuid();
        $targets = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($targets)) {
            return $eventId;
        }

        $now = now();
        $rows = [];
        foreach ($targets as $uid) {
            $rows[] = [
                'event_id' => $eventId,
                'user_id' => $uid,
                'tenant_id' => $tenantId,
                'plant_id' => $plantId,
                'work_order_id' => $workOrderId,
                'category' => $category,
                'action' => $action,
                'title' => Str::limit($title, 180, ''),
                'message' => $message,
                'reference' => $reference,
                'status' => $status,
                'href' => $href ?? '/notifications',
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            // DB unique index on (event_id, user_id) guarantees zero duplicate rows.
            DB::table('user_notifications')->insertOrIgnore($rows);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            app(FcmPushService::class)->sendToUsers(
                userIds: $targets,
                eventId: $eventId,
                title: $title,
                body: $message,
                href: $href,
                data: array_merge($meta, [
                    'category' => $category,
                    'work_order_id' => $workOrderId,
                    'reference' => $reference,
                    'status' => $status,
                ]),
            );
        } catch (Throwable $e) {
            report($e);
        }

        return $eventId;
    }
}

