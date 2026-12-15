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

    // Chế độ OpenAI-compatible (AI_PROVIDER=openai)
    private bool $openai;
    private string $baseUrl = '';
    private string $openaiEmbeddingModel = '';

    public function __construct()
    {
        $this->openai = strtolower((string) config('services.ai.provider')) === 'openai';

        if ($this->openai) {
            $this->key = (string) config('services.ai.key');
            $this->baseUrl = rtrim((string) config('services.ai.base_url'), '/');
            $this->chatModel = (string) config('services.ai.chat_model');
            $this->embeddingModel = '';
            $this->openaiEmbeddingModel = (string) config('services.ai.embedding_model');
            $this->chatModels = [$this->chatModel];

            return;
        }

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
        if ($this->openai) {
            return trim($this->key) !== '' && $this->baseUrl !== '' && trim($this->chatModel) !== '';
        }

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

        if ($this->openai) {
            return $this->openaiEmbed($text);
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

        if ($this->openai) {
            return $this->openaiGenerate($contents, $systemInstruction, $responseMimeType, $temperature);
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

    /**
     * Gọi /chat/completions chuẩn OpenAI. Nhận contents định dạng Gemini
     * (role user/model + parts) và trả về cấu trúc giống Gemini để extractText dùng chung.
     */
    private function openaiGenerate(
        array $contents,
        ?string $systemInstruction,
        ?string $responseMimeType,
        float $temperature
    ): ?array {
        $messages = [];

        $system = trim((string) $systemInstruction);
        if ($responseMimeType === 'application/json') {
            $system .= ($system !== '' ? "\n\n" : '')
                . 'Chỉ trả về một đối tượng JSON hợp lệ, không kèm markdown hay giải thích.';
        }
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        foreach ($contents as $item) {
            $text = [];
            foreach ((array) ($item['parts'] ?? []) as $part) {
                if (isset($part['text']) && is_string($part['text'])) {
                    $text[] = $part['text'];
                }
            }
            $text = trim(implode("\n", $text));
            if ($text === '') {
                continue;
            }

            $messages[] = [
                'role' => ($item['role'] ?? 'user') === 'model' ? 'assistant' : 'user',
                'content' => $text,
            ];
        }

        $payload = [
            'model' => $this->chatModel,
            'messages' => $messages,
            'temperature' => $temperature,
        ];

        $effort = trim((string) config('services.ai.reasoning_effort'));
        if ($effort !== '') {
            $payload['reasoning_effort'] = $effort;
        }

        try {
            $response = Http::timeout(90)
                ->withToken($this->key)
                ->acceptJson()
                ->post($this->baseUrl . '/chat/completions', $payload);

            if (!$response->successful()) {
                Log::warning('AI chat/completions failed', [
                    'model' => $this->chatModel,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 300),
                ]);

                return null;
            }

            $content = $response->json('choices.0.message.content');
            if (!is_string($content)) {
                return null;
            }

            // Bỏ phần suy luận nếu model trả về trong thẻ <think>
            $content = trim((string) preg_replace('/<think>.*?<\/think>/s', '', $content));

            return ['candidates' => [['content' => ['parts' => [['text' => $content]]]]]];
        } catch (\Throwable $e) {
            $this->logFailure('chat/completions', $e);

            return null;
        }
    }

    private function openaiEmbed(string $text): ?array
    {
        // Endpoint hiện tại không hỗ trợ embeddings: để trống AI_EMBEDDING_MODEL thì bỏ qua.
        if (trim($this->openaiEmbeddingModel) === '') {
            return null;
        }

        try {
            $response = Http::timeout(20)
                ->withToken($this->key)
                ->acceptJson()
                ->post($this->baseUrl . '/embeddings', [
                    'model' => $this->openaiEmbeddingModel,
                    'input' => $text,
                ]);

            if (!$response->successful()) {
                Log::warning('AI embeddings failed', [
                    'model' => $this->openaiEmbeddingModel,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 300),
                ]);

                return null;
            }

            $values = $response->json('data.0.embedding');

            return is_array($values) ? $values : null;
        } catch (\Throwable $e) {
            $this->logFailure('embeddings', $e);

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
