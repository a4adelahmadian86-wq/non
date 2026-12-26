<?php

namespace App\\Services\\Live;

use App\\Models\\StoreCourseLiveSession;
use App\\Models\\User;
use Illuminate\\Support\\Carbon;
use RuntimeException;

class LiveKitTokenService
{
    /**
     * Issue a short-lived LiveKit room token without exposing the API secret.
     * LiveKit creates rooms on first join; room lifecycle remains provider-owned.
     */
    public function issue(StoreCourseLiveSession $session, User $user, bool $canPublish): array
    {
        $config = config('services.livekit');
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $apiSecret = trim((string) ($config['api_secret'] ?? ''));
        $host = rtrim(trim((string) ($config['url'] ?? '')), '/');

        if (! ($config['enabled'] ?? false) || $apiKey === '' || $apiSecret === '' || $host === '') {
            throw new RuntimeException('live_video_provider_unavailable');
        }

        $room = $this->roomName($session);
        $now = now()->timestamp;
        $ttl = max(60, min(900, (int) ($config['token_ttl_seconds'] ?? 300)));
        $payload = [
            'iss' => $apiKey,
            'sub' => (string) $user->id,
            'nbf' => $now - 5,
            'iat' => $now,
            'exp' => $now + $ttl,
            'name' => mb_substr((string) $user->name, 0, 64),
            'video' => [
                'roomJoin' => true,
                'room' => $room,
                'canPublish' => $canPublish,
                'canSubscribe' => true,
                'canPublishData' => true,
            ],
        ];

        return [
            'url' => $host,
            'token' => $this->jwt($payload, $apiSecret),
            'room' => $room,
            'expires_at' => Carbon::createFromTimestamp($now + $ttl)->toIso8601String(),
        ];
    }

    public function roomName(StoreCourseLiveSession $session): string
    {
        return 'farast-course-live-' . (int) $session->id;
    }

    private function jwt(array $payload, string $secret): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $segments = [
            $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)),
            $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
        $signature = hash_hmac('sha256', implode('.', $segments), $secret, true);
        $segments[] = $this->base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
