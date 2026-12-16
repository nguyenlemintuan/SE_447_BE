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

    // Chế độ gọi qua gateway: AI_PROVIDER=openai (/chat/completions) hoặc anthropic (/messages)
    private bool $openai;
    private bool $anthropic = false;
    private string $baseUrl = '';
    private string $openaiEmbeddingModel = '';

    public function __construct()
    {
        $provider = strtolower(trim((string) config('services.ai.provider')));
        $this->anthropic = $provider === 'anthropic';
        $this->openai = $provider === 'openai' || $this->anthropic;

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
        return $this->chatJsonWithText($systemInstruction, $contents, $temperature)['json'];
    }

    /**
     * Như chatJson nhưng trả kèm văn bản gốc của model: khi model lờ định dạng JSON
     * (hay gặp ở hội thoại nhiều lượt) thì nơi gọi vẫn dùng được câu trả lời mà không phải gọi AI lần nữa.
     *
     * @return array{json: ?array, text: ?string}
     */
    public function chatJsonWithText(string $systemInstruction, array $contents, float $temperature = 0.4): array
    {
        $data = $this->generateContents($contents, $systemInstruction, 'application/json', $temperature);
        $text = $this->extractText($data);

        return ['json' => $this->decodeJson($text), 'text' => $text];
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

        if ($this->anthropic) {
            return $this->anthropicGenerate($contents, $system, $temperature, $responseMimeType === 'application/json');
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

    /**
     * Gọi /v1/messages chuẩn Anthropic (AI_PROVIDER=anthropic). Gateway chỉ cho phép định dạng này.
     * Trả về cấu trúc giống Gemini để extractText dùng chung.
     */
    private function anthropicGenerate(array $contents, string $system, float $temperature, bool $prefillJson = false): ?array
    {
        $messages = [];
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

            $role = ($item['role'] ?? 'user') === 'model' ? 'assistant' : 'user';

            // Anthropic yêu cầu tin nhắn đầu là user và hai vai luân phiên: gộp các tin liền nhau cùng vai
            if (empty($messages) && $role === 'assistant') {
                continue;
            }
            $last = count($messages) - 1;
            if ($last >= 0 && $messages[$last]['role'] === $role) {
                $messages[$last]['content'] .= "\n\n" . $text;
            } else {
                $messages[] = ['role' => $role, 'content' => $text];
            }
        }

        if (empty($messages)) {
            return null;
        }

        // Điền sẵn "{" ở lượt trả lời để ép model ra JSON: ở hội thoại nhiều lượt, model hay bắt chước
        // các câu trả lời văn bản trước đó trong lịch sử mà bỏ qua định dạng JSON được yêu cầu.
        if ($prefillJson && end($messages)['role'] === 'user') {
            $messages[] = ['role' => 'assistant', 'content' => '{'];
        }

        $payload = [
            'model' => $this->chatModel,
            'max_tokens' => 4096,
            'temperature' => $temperature,
            'messages' => $messages,
        ];
        if ($system !== '') {
            $payload['system'] = $system;
        }

        try {
            $response = Http::timeout(90)
                ->withHeaders([
                    'x-api-key' => $this->key,
                    'anthropic-version' => '2023-06-01',
                ])
                ->acceptJson()
                ->post($this->baseUrl . '/messages', $payload);

            if (!$response->successful()) {
                Log::warning('AI messages failed', [
                    'model' => $this->chatModel,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 300),
                ]);

                return null;
            }

            // Chỉ lấy các khối "text" (bỏ khối "thinking" của model suy luận)
            $content = collect((array) $response->json('content'))
                ->where('type', 'text')
                ->pluck('text')
                ->filter(fn ($t) => is_string($t))
                ->implode('');
            $content = trim((string) preg_replace('/<think>.*?<\/think>/s', '', $content));

            // Model có thể viết tiếp sau "{" đã điền sẵn (bắt đầu bằng "reply") hoặc lặp lại cả dấu "{"
            if ($prefillJson && str_starts_with($content, '"')) {
                $content = '{' . $content;
            }

            if ($content === '') {
                return null;
            }

            return ['candidates' => [['content' => ['parts' => [['text' => $content]]]]]];
        } catch (\Throwable $e) {
            $this->logFailure('messages', $e);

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

        // Model đôi khi viết thêm chữ trước/sau khối JSON: lấy đoạn từ "{" đầu tiên tới "}" cuối cùng
        if (!is_array($json)) {
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $json = json_decode(substr($text, $start, $end - $start + 1), true);
            }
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
