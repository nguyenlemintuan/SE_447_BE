<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    private string $key;
    private string $chatModel;
    private string $embeddingModel;
    private array $chatModels;

    public function __construct()
    {
        $this->key = (string) config('services.gemini.key');
        $this->chatModel = (string) config('services.gemini.chat_model', 'gemini-3.6-flash');
        $this->embeddingModel = (string) config('services.gemini.embedding_model', 'gemini-embedding-001');

        $fallback = (string) config('services.gemini.fallback_chat_model', 'gemini-3.5-flash');
        $this->chatModels = array_values(array_unique(array_filter([
            $this->chatModel,
            $fallback,
            'gemini-flash-latest',
        ])));
    }

    public function configured(): bool
    {
        return trim($this->key) !== '';
    }

    public function generateText(string $prompt): ?string
    {
        $data = $this->generateContents([
            ['role' => 'user', 'parts' => [['text' => $prompt]]],
        ], null, null, 0.4);

        return $this->extractText($data);
    }

    public function generateJson(string $prompt): ?array
    {
        $data = $this->generateContents([
            ['role' => 'user', 'parts' => [['text' => $prompt]]],
        ], null, 'application/json', 0.4);

        return $this->decodeJson($this->extractText($data));
    }

    public function chatText(string $systemInstruction, array $contents, float $temperature = 0.4): ?string
    {
        $data = $this->generateContents($contents, $systemInstruction, null, $temperature);

        return $this->extractText($data);
    }

    public function chatJson(string $systemInstruction, array $contents, float $temperature = 0.4): ?array
    {
        $data = $this->generateContents($contents, $systemInstruction, 'application/json', $temperature);

        return $this->decodeJson($this->extractText($data));
    }

    public function embed(string $text): ?array
    {
        if (!$this->configured()) {
            return null;
        }

        try {
            $response = Http::timeout(20)->post($this->url($this->embeddingModel, 'embedContent'), [
                'content' => [
                    'parts' => [['text' => $text]],
                ],
            ]);

            if (!$response->successful()) {
                Log::warning('Gemini embedContent failed', [
                    'model' => $this->embeddingModel,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 300),
                ]);

                return null;
            }

            return $response->json()['embedding']['values'] ?? null;
        } catch (\Throwable $e) {
            $this->logFailure('embedContent', $e);

            return null;
        }
    }

    private function generateContents(
        array $contents,
        ?string $systemInstruction,
        ?string $responseMimeType,
        float $temperature
    ): ?array {
        if (!$this->configured()) {
            return null;
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => ['temperature' => $temperature],
        ];

        if ($systemInstruction !== null && trim($systemInstruction) !== '') {
            $payload['systemInstruction'] = [
                'parts' => [['text' => $systemInstruction]],
            ];
        }

        if ($responseMimeType) {
            $payload['generationConfig']['responseMimeType'] = $responseMimeType;
        }

        try {
            foreach ($this->chatModels as $model) {
                $response = Http::timeout(60)->post($this->url($model, 'generateContent'), $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                Log::warning('Gemini generateContent failed', [
                    'model' => $model,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 300),
                ]);

                if (!in_array($response->status(), [404, 429, 500, 502, 503, 504], true)) {
                    break;
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->logFailure('generateContent', $e);

            return null;
        }
    }

    private function extractText(?array $data): ?string
    {
        $parts = $data['candidates'][0]['content']['parts'] ?? [];

        if (!is_array($parts)) {
            return null;
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        $text = trim(implode("\n", $chunks));

        return $text !== '' ? $text : null;
    }

    private function decodeJson(?string $text): ?array
    {
        if (!$text) {
            return null;
        }

        $json = json_decode($text, true);

        if (!is_array($json)) {
            $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text));
            $json = json_decode((string) $clean, true);
        }

        return is_array($json) ? $json : null;
    }

    private function url(string $model, string $method): string
    {
        return "https://generativelanguage.googleapis.com/v1beta/models/{$model}:{$method}?key={$this->key}";
    }

    private function logFailure(string $method, \Throwable $e): void
    {
        Log::error("Gemini {$method} failed: " . preg_replace('/key=[^&\s]+/', 'key=***', $e->getMessage()));
    }
}
