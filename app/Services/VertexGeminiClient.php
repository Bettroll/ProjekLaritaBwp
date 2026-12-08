<?php

namespace App\Services;

use Google\Auth\ApplicationDefaultCredentials;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class VertexGeminiClient
{
    /**
     * Kirim prompt ke Gemini (Vertex AI) dan minta jawaban berupa JSON sesuai schema.
     * Mengembalikan null bila gagal, supaya pemanggil bisa memakai fallback baseline.
     */
    public function generateJson(string $prompt, array $schema): ?array
    {
        $project  = config('services.vertex.project');
        $location = config('services.vertex.location', 'global');
        $model    = config('services.vertex.model');

        if (! $project || ! $model) {
            Log::warning('Vertex AI belum dikonfigurasi (VERTEX_PROJECT / VERTEX_MODEL kosong).');
            return null;
        }

        $host = $location === 'global' ? 'aiplatform.googleapis.com' : "{$location}-aiplatform.googleapis.com";
        $url  = "https://{$host}/v1/projects/{$project}/locations/{$location}/publishers/google/models/{$model}:generateContent";

        try {
            // Token akses dari service account Cloud Run (atau gcloud ADC di laptop)
            $token = ApplicationDefaultCredentials::getCredentials('https://www.googleapis.com/auth/cloud-platform')
                ->fetchAuthToken()['access_token'] ?? null;

            if (! $token) {
                Log::warning('Vertex AI: gagal mendapatkan access token (cek Application Default Credentials).');
                return null;
            }

            $response = Http::withToken($token)
                ->timeout(90)
                ->retry(2, 2000, throw: false)
                ->post($url, [
                    'contents' => [[
                        'role'  => 'user',
                        'parts' => [['text' => $prompt]],
                    ]],
                    'generationConfig' => [
                        'temperature'      => 0.2,
                        'responseMimeType' => 'application/json',
                        'responseSchema'   => $schema,
                    ],
                ]);

            if ($response->failed()) {
                Log::warning('Vertex AI gagal', ['status' => $response->status(), 'body' => $response->body()]);
                return null;
            }

            $text = $response->json('candidates.0.content.parts.0.text');
            $data = $text ? json_decode($text, true) : null;

            return is_array($data) ? $data : null;
        } catch (Throwable $e) {
            Log::warning('Vertex AI error: '.$e->getMessage());
            return null;
        }
    }
}
