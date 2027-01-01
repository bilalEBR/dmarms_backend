<?php

namespace App\Foundation\Notifications;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dependency-free Firebase Cloud Messaging (HTTP v1 API) sender.
 * Uses OpenSSL RS256 service-account JWT exchange + cached OAuth2 access token.
 * Designed to fail safely so it NEVER breaks Reverb broadcasts or HTTP requests.
 */
class FcmPushService
{
    private const CACHE_KEY = 'dmarms_fcm_oauth_token';
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function credentialsPath(): string
    {
        return config('services.firebase.credentials')
            ?: storage_path('app/firebase-credentials.json');
    }

    public function isConfigured(): bool
    {
        $inline = config('services.firebase.credentials_json');
        if (is_string($inline) && trim($inline) !== '') {
            return true;
        }

        return is_file($this->credentialsPath());
    }

    /**
     * Send a deduplicated web/mobile push notification to all registered tokens of the given users.
     *
     * @param  array<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function sendToUsers(
        array $userIds,
        string $eventId,
        string $title,
        string $body,
        ?string $href = null,
        array $data = [],
    ): void {
        if (empty($userIds) || ! $this->isConfigured()) {
            return;
        }

        $tokens = DB::table('user_device_tokens')
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->pluck('token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($tokens)) {
            return;
        }

        try {
            $creds = $this->loadCredentials();
            $projectId = $creds['project_id'] ?? null;
            $accessToken = $this->getAccessToken($creds);
            if (! $projectId || ! $accessToken) {
                return;
            }

            $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
            $stringData = [
                'event_id' => $eventId,
                'title' => $title,
                'body' => $body,
                'href' => (string) ($href ?? '/notifications'),
            ];
            foreach ($data as $k => $v) {
                if ($v !== null) {
                    $stringData[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
                }
            }

            $staleTokens = [];
            foreach ($tokens as $token) {
                $payload = [
                    'message' => [
                        'token' => $token,
                        'data' => $stringData,
                        'webpush' => [
                            'headers' => [
                                'Urgency' => 'high',
                                'TTL' => '604800', // 7 days for offline devices
                            ],
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                                'tag' => $eventId,
                                'renotify' => false,
                            ],
                            'fcm_options' => [
                                'link' => (string) ($href ?? '/notifications'),
                            ],
                        ],
                    ],
                ];

                $res = Http::withToken($accessToken)
                    ->timeout(6)
                    ->post($endpoint, $payload);

                if ($res->status() === 404 || str_contains($res->body(), 'UNREGISTERED')) {
                    $staleTokens[] = $token;
                } elseif ($res->failed()) {
                    Log::warning('FCM send failed', [
                        'status' => $res->status(),
                        'body' => $res->body(),
                    ]);
                }
            }

            if (! empty($staleTokens)) {
                DB::table('user_device_tokens')->whereIn('token', $staleTokens)->delete();
            }
        } catch (Throwable $e) {
            Log::warning('FCM push skipped safely: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCredentials(): array
    {
        $inline = config('services.firebase.credentials_json');
        if (is_string($inline) && trim($inline) !== '') {
            $raw = trim($inline);
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                $b64 = base64_decode($raw, true);
                $decoded = is_string($b64) ? json_decode($b64, true) : null;
            }
            return is_array($decoded) ? $decoded : [];
        }

        $raw = file_get_contents($this->credentialsPath());
        $decoded = json_decode($raw ?: '{}', true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $creds
     */
    private function getAccessToken(array $creds): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientEmail = $creds['client_email'] ?? null;
        $privateKey = $creds['private_key'] ?? null;
        $tokenUri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        if (! $clientEmail || ! $privateKey) {
            return null;
        }

        $now = time();
        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64Url(json_encode([
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signature = '';
        $ok = openssl_sign("{$header}.{$claims}", $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (! $ok) {
            return null;
        }

        $jwt = "{$header}.{$claims}." . $this->base64Url($signature);
        $res = Http::asForm()->timeout(6)->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        if ($res->failed()) {
            Log::warning('FCM OAuth token exchange failed', ['status' => $res->status()]);
            return null;
        }

        $token = $res->json('access_token');
        if (is_string($token) && $token !== '') {
            Cache::put(self::CACHE_KEY, $token, now()->addMinutes(50));
            return $token;
        }

        return null;
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

