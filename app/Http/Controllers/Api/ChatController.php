<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OllamaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

class ChatController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $conversations = collect(session('chat_conversations', []))
            ->sortByDesc(fn($conversation) => $conversation['updated_at'] ?? now()->toDateTimeString())
            ->values();

        return response()->json($conversations);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
        ]);

        $conversations = session('chat_conversations', []);
        $messagesStore = session('chat_messages', []);

        $id = $this->generateConversationId($conversations);

        $conversation = [
            'id' => $id,
            'title' => $validated['title'] ?: 'New Chat',
            'updated_at' => now()->toDateTimeString(),
        ];

        $conversations[] = $conversation;
        $messagesStore[$id] = [];

        session([
            'chat_conversations' => $conversations,
            'chat_messages' => $messagesStore,
        ]);

        return response()->json($conversation, 201);
    }

    public function showMessages(Request $request, int $conversation): JsonResponse
    {
        $messagesStore = session('chat_messages', []);

        return response()->json($messagesStore[$conversation] ?? []);
    }

    public function storeMessage(Request $request, int $conversation, OllamaService $ollama)
    {
        $validated = $request->validate([
            'content' => ['nullable', 'string', 'max:4000'],
            'file' => ['nullable', 'file', 'mimes:pdf,txt', 'max:10240'],
        ]);

        if (empty($validated['content']) && !$request->hasFile('file')) {
            return response()->json(['error' => 'Please provide a message or a document.'], 422);
        }

        $textContent = $validated['content'] ?? 'Please review the attached document.';

        $conversations = session('chat_conversations', []);
        $messagesStore = session('chat_messages', []);

        $conversationExists = collect($conversations)->contains(fn($item) => (int) $item['id'] === $conversation);

        if (!$conversationExists) {
            return response()->json([
                'error' => 'Conversation not found.',
            ], 404);
        }

        $existingMessages = $messagesStore[$conversation] ?? [];

        $documentContext = '';
        $attachedFile = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $attachedFile = $file->getClientOriginalName();
            
            try {
                if ($file->extension() === 'txt' || $file->getClientOriginalExtension() === 'txt') {
                    $documentContext = file_get_contents($file->getRealPath());
                } else if ($file->extension() === 'pdf' || $file->getClientOriginalExtension() === 'pdf') {
                    $parser = new \Smalot\PdfParser\Parser();
                    $pdf = $parser->parseFile($file->getRealPath());
                    $documentContext = $pdf->getText();
                }
                
                $documentContext = trim(preg_replace('/\s+/', ' ', $documentContext));
            } catch (\Exception $e) {
                return response()->json(['error' => 'Failed to parse the uploaded document.'], 422);
            }
        }

        $userMessage = [
            'id' => $this->generateMessageId($existingMessages),
            'role' => 'user',
            'content' => $textContent,
            'attached_file' => $attachedFile,
            'document_context' => $documentContext ?: null,
            'created_at' => now()->toDateTimeString(),
        ];

        $existingMessages[] = $userMessage;

        // Save optimistic user message so it isn't lost if the stream fails early.
        $messagesStore[$conversation] = $existingMessages;
        session(['chat_messages' => $messagesStore]);
        session()->save();

        $llmMessages = collect($existingMessages)
            ->map(function ($message) {
                $content = $message['content'];
                if (!empty($message['document_context'])) {
                    $content = "[Attached Document: " . $message['attached_file'] . "]\n\n" . $message['document_context'] . "\n\n[User Prompt]: " . $content;
                }
                return [
                    'role' => $message['role'],
                    'content' => $content,
                ];
            })
            ->values()
            ->all();

        return response()->stream(function () use ($ollama, $llmMessages, $conversation, $userMessage, $validated) {
            $fullReplyContent = '';
            
            // First flush any headers
            if (ob_get_level() > 0) {
                ob_end_flush();
            }

            try {
                // Send the user message object immediately so the frontend has its ID
                echo "data: " . json_encode(['type' => 'user_message', 'message' => $userMessage]) . "\n\n";
                flush();

                $ollama->streamChat($llmMessages, function ($chunk, $done) use (&$fullReplyContent) {
                    $fullReplyContent .= $chunk;
                    echo "data: " . json_encode(['type' => 'chunk', 'content' => $chunk]) . "\n\n";
                    flush();
                });

                // Finalize session save inside stream callback
                $conversations = session('chat_conversations', []);
                $messagesStore = session('chat_messages', []);
                $existingMessages = $messagesStore[$conversation] ?? [];

                $assistantMessage = [
                    'id' => $this->generateMessageId($existingMessages),
                    'role' => 'assistant',
                    'content' => $fullReplyContent,
                    'created_at' => now()->toDateTimeString(),
                ];

                $existingMessages[] = $assistantMessage;
                $messagesStore[$conversation] = $existingMessages;

                $conversations = collect($conversations)
                    ->map(function ($item) use ($conversation, $validated) {
                        if ((int) $item['id'] !== $conversation) {
                            return $item;
                        }

                        $title = $item['title'];
                        if ($title === 'New Chat') {
                            $title = Str::limit($textContent, 48, '…');
                        }

                        $item['title'] = $title;
                        $item['updated_at'] = now()->toDateTimeString();

                        return $item;
                    })
                    ->values()
                    ->all();

                session([
                    'chat_conversations' => $conversations,
                    'chat_messages' => $messagesStore,
                ]);
                session()->save();

                echo "data: " . json_encode(['type' => 'done', 'message' => $assistantMessage]) . "\n\n";
                flush();

            } catch (\Exception $e) {
                echo "data: " . json_encode(['type' => 'error', 'error' => $e->getMessage()]) . "\n\n";
                flush();
            }

        }, 200, [
            'Cache-Control' => 'no-cache',
            'Content-Type' => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function destroy(Request $request, int $conversation): JsonResponse
    {
        $conversations = collect(session('chat_conversations', []))
            ->reject(fn($item) => (int) $item['id'] === $conversation)
            ->values()
            ->all();

        $messagesStore = session('chat_messages', []);
        unset($messagesStore[$conversation]);

        session([
            'chat_conversations' => $conversations,
            'chat_messages' => $messagesStore,
        ]);

        return response()->json([], 204);
    }

    protected function generateConversationId(array $conversations): int
    {
        $maxId = collect($conversations)->max('id');

        return $maxId ? ((int) $maxId + 1) : 1;
    }

    protected function generateMessageId(array $messages): int
    {
        $maxId = collect($messages)->max('id');

        return $maxId ? ((int) $maxId + 1) : 1;
    }
}