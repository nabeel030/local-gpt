<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OllamaService
{
    public function chat(array $messages, ?string $model = null): array
    {
        $baseUrl = rtrim(config('services.ollama.base_url'), '/');
        $model ??= config('services.ollama.model', 'llama3.2:1b');
        $timeout = (int) config('services.ollama.timeout', 120);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$baseUrl}/api/chat", [
                    'model' => $model,
                    'messages' => $messages,
                    'stream' => false,
                    'keep_alive' => '10m',
                    'options' => [
                        'temperature' => 0.7,
                    ],
                ]);

            if (!$response->successful()) {
                throw new RuntimeException(
                    $response->json('error')
                    ?? $response->body()
                    ?? 'Ollama request failed.'
                );
            }

            $data = $response->json();

            if (!isset($data['message']['content'])) {
                throw new RuntimeException('Invalid Ollama response.');
            }

            return [
                'content' => $data['message']['content'],
                'raw' => $data,
                'usage' => [
                    'total_duration' => $data['total_duration'] ?? null,
                    'load_duration' => $data['load_duration'] ?? null,
                    'prompt_eval_count' => $data['prompt_eval_count'] ?? null,
                    'eval_count' => $data['eval_count'] ?? null,
                ],
            ];
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not connect to Ollama: ' . $e->getMessage());
        }
    }

    public function streamChat(array $messages, callable $onChunk, ?string $model = null): void
    {
        $baseUrl = rtrim(config('services.ollama.base_url'), '/');
        $model ??= config('services.ollama.model', 'llama3.2:1b');
        $timeout = (int) config('services.ollama.timeout', 120);

        try {
            $response = Http::timeout($timeout)
                ->withOptions(['stream' => true])
                ->post("{$baseUrl}/api/chat", [
                    'model' => $model,
                    'messages' => $messages,
                    'stream' => true,
                    'keep_alive' => '10m',
                    'options' => [
                        'temperature' => 0.7,
                    ],
                ]);

            if (!$response->successful()) {
                throw new RuntimeException('Ollama request failed.');
            }

            $body = $response->toPsrResponse()->getBody();
            $buffer = '';

            while (!$body->eof()) {
                $chunk = $body->read(1024);
                $buffer .= $chunk;

                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);

                    if (!empty(trim($line))) {
                        $data = json_decode($line, true);
                        if (isset($data['message']['content'])) {
                            $onChunk($data['message']['content'], $data['done'] ?? false);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not connect to Ollama: ' . $e->getMessage());
        }
    }
}