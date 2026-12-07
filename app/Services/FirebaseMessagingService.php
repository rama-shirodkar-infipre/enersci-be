<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirebaseMessagingService
{
    /** Send one push message with Firebase Cloud Messaging HTTP v1. */
    public function send(string $deviceToken, string $title, string $body): string
    {
        $projectId = (string) config('services.firebase.project_id');
        $serviceAccountPath = (string) config('services.firebase.service_account_path');

        if ($projectId === '' || $serviceAccountPath === '' || ! is_file($serviceAccountPath)) {
            throw new RuntimeException('firebase_not_configured');
        }

        $response = Http::acceptJson()
            ->withToken($this->accessToken($serviceAccountPath))
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => [
                    'token' => $deviceToken,
                    'notification' => ['title' => $title, 'body' => $body],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('firebase_http_'.$response->status());
        }

        return (string) $response->json('name', 'firebase_message_sent');
    }

    private function accessToken(string $serviceAccountPath): string
    {
        return Cache::remember('firebase.messaging.access_token', now()->addMinutes(50), function () use ($serviceAccountPath): string {
            $serviceAccount = json_decode((string) file_get_contents($serviceAccountPath), true);
            if (! is_array($serviceAccount)
                || empty($serviceAccount['client_email'])
                || empty($serviceAccount['private_key'])
                || empty($serviceAccount['token_uri'])) {
                throw new RuntimeException('firebase_service_account_invalid');
            }

            $issuedAt = time();
            $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $claims = $this->base64UrlEncode(json_encode([
                'iss' => $serviceAccount['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $serviceAccount['token_uri'],
                'iat' => $issuedAt,
                'exp' => $issuedAt + 3600,
            ], JSON_THROW_ON_ERROR));
            $unsignedToken = $header.'.'.$claims;

            if (! openssl_sign($unsignedToken, $signature, $serviceAccount['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('firebase_jwt_signing_failed');
            }

            $jwt = $unsignedToken.'.'.$this->base64UrlEncode($signature);
            $response = Http::asForm()->timeout(10)->post($serviceAccount['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('firebase_oauth_failed');
            }

            return $response->json('access_token');
        });
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
