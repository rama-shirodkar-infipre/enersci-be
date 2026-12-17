<?php

namespace App\Services;

use Illuminate\Support\Str;

class LiveKitTokenService
{
    public function isConfigured(): bool
    {
        return trim((string) config('services.livekit.url')) !== ''
            && trim((string) config('services.livekit.api_key')) !== ''
            && trim((string) config('services.livekit.api_secret')) !== '';
    }

    public function websocketUrl(): string
    {
        $raw = rtrim(trim((string) config('services.livekit.url')), '/');
        if (str_starts_with($raw, 'https://')) {
            return 'wss://'.substr($raw, 8);
        }
        if (str_starts_with($raw, 'http://')) {
            return 'ws://'.substr($raw, 7);
        }

        return $raw;
    }

    public function roomNameForConsultation(int $consultationId): string
    {
        return 'consultation-'.$consultationId;
    }

    /** @param array<string, mixed> $videoGrants */
    public function createParticipantToken(
        string $roomName,
        string $identity,
        string $participantName,
        array $videoGrants = [],
    ): string {
        $apiKey = trim((string) config('services.livekit.api_key'));
        $apiSecret = trim((string) config('services.livekit.api_secret'));
        $ttlSeconds = max(60, (int) config('services.livekit.token_ttl_seconds', 3600));
        $now = time();

        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $payload = [
            'iss' => $apiKey,
            'sub' => $identity,
            'name' => $participantName,
            'jti' => $identity.'-'.Str::uuid(),
            'nbf' => $now - 10,
            'exp' => $now + $ttlSeconds,
            'video' => array_merge([
                'roomJoin' => true,
                'room' => $roomName,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
            ], $videoGrants),
        ];

        $segments = [
            $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)),
            $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $apiSecret, true);
        $segments[] = $this->base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
