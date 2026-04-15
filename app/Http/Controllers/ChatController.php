<?php

namespace App\Http\Controllers;

use App\Services\OllamaService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ChatController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Chat/Index', [
            'initialMessages' => [],
        ]);
    }

    public function store(Request $request, OllamaService $ollama)
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'messages' => ['nullable', 'array'],
            'messages.*.role' => ['required', 'string', 'in:system,user,assistant'],
            'messages.*.content' => ['required', 'string'],
        ]);

        $messages = $validated['messages'] ?? [];

        $messages[] = [
            'role' => 'user',
            'content' => $validated['message'],
        ];

        try {
            $reply = $ollama->chat($messages);

            return back()->with([
                'chat_reply' => [
                    'role' => 'assistant',
                    'content' => $reply['content'],
                ],
                'chat_usage' => $reply['usage'],
                'chat_error' => null,
            ]);
        } catch (RuntimeException $e) {
            return back()->with([
                'chat_error' => $e->getMessage(),
            ]);
        }
    }
}
