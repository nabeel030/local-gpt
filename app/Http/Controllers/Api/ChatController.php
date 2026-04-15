<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\OllamaService;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    /**
     * Get all conversations for the authenticated user.
     */
    public function index(Request $request)
    {
        $conversations = $request->user()->conversations()->orderByDesc('updated_at')->get();
        return response()->json($conversations);
    }

    /**
     * Store a new conversation.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
        ]);

        $conversation = $request->user()->conversations()->create([
            'title' => $validated['title'],
        ]);

        return response()->json($conversation, 201);
    }

    /**
     * Delete a conversation.
     */
    public function destroy(Conversation $conversation, Request $request)
    {
        if ($conversation->user_id !== $request->user()->id) {
            abort(403);
        }

        $conversation->delete();

        return response()->json(null, 204);
    }

    /**
     * Get messages for a specific conversation.
     */
    public function showMessages(Conversation $conversation, Request $request)
    {
        if ($conversation->user_id !== $request->user()->id) {
            abort(403);
        }

        $messages = $conversation->messages()->orderBy('id', 'asc')->get();
        
        return response()->json($messages);
    }

    /**
     * Store a user message and get the AI reply.
     */
    public function storeMessage(Conversation $conversation, Request $request, OllamaService $ollama)
    {
        if ($conversation->user_id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:4000'],
        ]);

        // 1. Save User Message
        $userMessage = $conversation->messages()->create([
            'role' => 'user',
            'content' => $validated['content'],
        ]);

        // Update conversation timestamp
        $conversation->touch();

        // 2. Fetch history for context
        $history = $conversation->messages()
            ->select('role', 'content')
            ->orderBy('id', 'asc')
            ->get()
            ->toArray();

        // 3. Ask Ollama
        try {
            $reply = $ollama->chat($history);
            
            // 4. Save Assistant Message
            $assistantMessage = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $reply['content'],
            ]);

            return response()->json([
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
                'usage' => $reply['usage'] ?? null,
            ]);

        } catch (\RuntimeException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
