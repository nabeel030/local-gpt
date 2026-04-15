<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OllamaService
{
    public function chat(array $messages, ?string $model = null): array
    {
        $baseUrl = rtrim(config('services.ollama.base_url'), '/');
        $model ??= config('services.ollama.model', 'llama3.2');
        $timeout = (int) config('services.ollama.timeout', 120);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$baseUrl}/api/chat", [
                    'model' => $model,
                    'messages' => $messages,
                    'stream' => false,
                    'options' => [
                        'temperature' => 0.7,
                    ],
                    'keep_alive' => '5m',
                ])
                ->throw();

            $data = $response->json();

            if (! isset($data['message']['content'])) {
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
        } catch (ConnectionException $e) {
            throw new RuntimeException('Could not connect to Ollama. Make sure Ollama is running.');
        } catch (RequestException $e) {
            $message = $e->response?->json('error')
                ?? $e->response?->body()
                ?? 'Ollama request failed.';

            throw new RuntimeException($message);
        }
    }
}
