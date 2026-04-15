<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import apiChatController from '@/actions/App/Http/Controllers/Api/ChatController';
import { computed, nextTick, onMounted, ref } from 'vue';

type ChatMessage = {
    id?: number;
    role: 'system' | 'user' | 'assistant';
    content: string;
    created_at?: string;
};

type Conversation = {
    id: number;
    title: string;
    messages?: ChatMessage[];
    updated_at?: string;
};

// ── API Helpers ───────────────────────────────────────────────────────────────
function getCsrfToken() {
    const match = document.cookie.match(new RegExp('(^|;\\s*)XSRF-TOKEN=([^;]*)'));
    return match ? decodeURIComponent(match[2]) : null;
}

async function apiFetch(url: string, options: RequestInit = {}) {
    const headers = new Headers(options.headers || {});
    headers.set('Accept', 'application/json');
    headers.set('Content-Type', 'application/json');
    
    const csrfToken = getCsrfToken();
    if (csrfToken) {
        headers.set('X-XSRF-TOKEN', csrfToken);
    }

    const response = await fetch(url, { ...options, headers });
    if (!response.ok) {
        throw new Error(`API Error: ${response.status}`);
    }
    return response.status === 204 ? null : await response.json();
}

// ── State ─────────────────────────────────────────────────────────────────────
const conversations = ref<Conversation[]>([]);
const activeId = ref<number | null>(null);
const sidebarOpen = ref(true);

const messages = ref<ChatMessage[]>([]);
const processing = ref(false);
const fetchError = ref<string | null>(null);

const activeConversation = computed(() =>
    conversations.value.find((c) => c.id === activeId.value) ?? null,
);

const draftMessage = ref('');
const messagesEndRef = ref<HTMLElement | null>(null);
const textareaRef = ref<HTMLTextAreaElement | null>(null);

// ── Initialization ────────────────────────────────────────────────────────────
onMounted(async () => {
    try {
        const data = await apiFetch(apiChatController.index.url());
        conversations.value = data;
        if (conversations.value.length > 0) {
            await selectConversation(conversations.value[0].id);
        }
    } catch (e) {
        fetchError.value = "Failed to load conversations.";
    }
});

// ── Actions ───────────────────────────────────────────────────────────────────
async function newConversation() {
    activeId.value = null;
    messages.value = [];
    draftMessage.value = '';
    fetchError.value = null;
}

async function selectConversation(id: number) {
    if (activeId.value === id) return;
    
    activeId.value = id;
    draftMessage.value = '';
    fetchError.value = null;
    messages.value = []; // Clear while loading

    try {
        const data = await apiFetch(apiChatController.showMessages.url({ conversation: id }));
        messages.value = data;
        scrollToBottom();
    } catch (e) {
        fetchError.value = "Failed to load messages.";
    }
}

async function deleteConversation(id: number) {
    try {
        await apiFetch(apiChatController.destroy.url({ conversation: id }), { method: 'DELETE' });
        conversations.value = conversations.value.filter((c) => c.id !== id);
        
        if (activeId.value === id) {
            if (conversations.value.length > 0) {
                await selectConversation(conversations.value[0].id);
            } else {
                await newConversation();
            }
        }
    } catch (e) {
        fetchError.value = "Failed to delete conversation.";
    }
}

function scrollToBottom() {
    nextTick(() => {
        messagesEndRef.value?.scrollIntoView({ behavior: 'smooth' });
    });
}

async function sendMessage() {
    const text = draftMessage.value.trim();
    if (!text || processing.value) return;

    processing.value = true;
    fetchError.value = null;
    draftMessage.value = ''; // Clear input immediately
    
    // Reset textarea height
    if (textareaRef.value) {
        textareaRef.value.style.height = 'auto';
    }

    try {
        // If it's a new conversation, create it first
        let currentConvId = activeId.value;
        if (!currentConvId) {
            const title = text.slice(0, 48) + (text.length > 48 ? '…' : '');
            const newConv = await apiFetch(apiChatController.store.url(), {
                method: 'POST',
                body: JSON.stringify({ title })
            });
            conversations.value.unshift(newConv);
            activeId.value = newConv.id;
            currentConvId = newConv.id;
        }

        // Optimistically push the user message
        messages.value.push({
            role: 'user',
            content: text,
        });
        scrollToBottom();

        // Send to API
        const responseData = await apiFetch(apiChatController.storeMessage.url({ conversation: currentConvId }), {
            method: 'POST',
            body: JSON.stringify({ content: text })
        });

        // The API returns both the exact user_message stored and the assistant_message
        if (responseData.error) {
            throw new Error(responseData.error);
        }

        // Remove the optimistic user message and append the real saved ones for consistency,
        // or simply append the assistant message.
        messages.value.pop(); // Remove optimistic
        messages.value.push(responseData.user_message);
        messages.value.push(responseData.assistant_message);
        
        scrollToBottom();
    } catch (e: any) {
        fetchError.value = e.message || "Failed to send message.";
        // On error, let user try again by restoring text if needed, or just show error.
    } finally {
        processing.value = false;
    }
}

function handleKeydown(e: KeyboardEvent) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
}

function autoResize(e: Event) {
    const el = e.target as HTMLTextAreaElement;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 200) + 'px';
}

function formatTime(ts?: string) {
    if (!ts) return '';
    return new Date(ts).toLocaleDateString([], { month: 'short', day: 'numeric' });
}
</script>

<template>
    <Head title="AI Chat" />

    <div class="flex flex-1 flex-row h-full overflow-hidden">
        <!-- ── Sidebar ── -->
        <aside
            :class="[
                'flex flex-col border-r border-sidebar-border/70 bg-sidebar transition-all duration-300 dark:border-sidebar-border',
                sidebarOpen ? 'w-64' : 'w-0 border-r-0 overflow-hidden',
            ]"
        >
            <!-- Header -->
            <div class="flex items-center justify-between px-3 py-3 border-b border-sidebar-border/70 dark:border-sidebar-border">
                <span class="text-sm font-semibold text-sidebar-foreground tracking-wide whitespace-nowrap">Conversations</span>
                <button
                    @click="newConversation"
                    title="New chat"
                    class="flex items-center justify-center w-7 h-7 rounded-lg hover:bg-sidebar-accent text-sidebar-foreground/70 hover:text-sidebar-foreground transition-colors"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                    </svg>
                </button>
            </div>

            <!-- Conversation list -->
            <div class="flex-1 overflow-y-auto py-2 space-y-0.5 px-2">
                <div v-if="conversations.length === 0" class="px-2 py-6 text-center text-xs text-sidebar-foreground/50">
                    No conversations yet.<br />Start a new chat!
                </div>

                <button
                    v-for="conv in conversations"
                    :key="conv.id"
                    @click="selectConversation(conv.id)"
                    :class="[
                        'group relative w-full flex items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors',
                        conv.id === activeId
                            ? 'bg-sidebar-accent text-sidebar-accent-foreground font-medium'
                            : 'text-sidebar-foreground/80 hover:bg-sidebar-accent/60 hover:text-sidebar-foreground',
                    ]"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 shrink-0 opacity-60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                    </svg>
                    <span class="flex-1 truncate text-xs">{{ conv.title }}</span>
                    <span class="shrink-0 text-[10px] opacity-40">{{ formatTime(conv.updated_at) }}</span>
                    <!-- Delete button -->
                    <button
                        @click.stop="deleteConversation(conv.id)"
                        class="absolute right-2 hidden group-hover:flex items-center justify-center w-5 h-5 rounded hover:bg-destructive/20 hover:text-destructive text-sidebar-foreground/50 transition-colors"
                        title="Delete"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </button>
            </div>
        </aside>

        <!-- ── Main chat area ── -->
        <div class="flex flex-1 flex-col h-full bg-background min-w-0">
            <!-- Top bar -->
            <div class="flex-none flex items-center gap-2 border-b border-sidebar-border/70 px-4 py-2.5 dark:border-sidebar-border bg-background z-10 shrink-0">
                <button
                    @click="sidebarOpen = !sidebarOpen"
                    class="flex items-center justify-center w-8 h-8 rounded-lg hover:bg-muted text-muted-foreground hover:text-foreground transition-colors"
                    :title="sidebarOpen ? 'Hide sidebar' : 'Show sidebar'"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                </button>
                <h1 class="text-sm font-semibold text-foreground truncate">
                    {{ activeConversation?.title ?? 'Local AI Chat' }}
                </h1>
                <span class="ml-auto text-xs text-muted-foreground hidden sm:inline">Powered by Ollama</span>
                <button
                    @click="newConversation"
                    class="ml-2 flex items-center gap-1.5 rounded-lg border border-border px-2.5 py-1.5 text-xs font-medium text-foreground hover:bg-muted transition-colors"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                    </svg>
                    New Chat
                </button>
            </div>

            <!-- Messages area wrapper with native scrollability -->
            <div class="relative flex-1 min-h-0">
                <div class="absolute inset-0 overflow-y-auto px-4 py-6 space-y-6">
                    <!-- Empty state -->
                <div v-if="messages.length === 0 && !processing" class="flex flex-col items-center justify-center h-full gap-4 text-center">
                    <div class="w-14 h-14 rounded-2xl bg-primary/10 flex items-center justify-center">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-7 h-7 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                        </svg>
                    </div>
                    <div>
                        <p class="text-lg font-semibold text-foreground">How can I help you?</p>
                        <p class="text-sm text-muted-foreground mt-1">Start a conversation with your local AI model.</p>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-2 w-full max-w-md">
                        <button
                            v-for="prompt in ['Explain a concept to me', 'Help me write something', 'Debug my code', 'Summarize a topic']"
                            :key="prompt"
                            @click="draftMessage = prompt"
                            class="rounded-xl border border-border px-3 py-2.5 text-left text-sm text-foreground hover:bg-muted transition-colors"
                        >
                            {{ prompt }}
                        </button>
                    </div>
                </div>

                <!-- Message list -->
                <template v-else>
                    <div
                        v-for="(item, index) in messages"
                        :key="index"
                        :class="['flex gap-3', item.role === 'user' ? 'justify-end' : 'justify-start']"
                    >
                        <!-- Assistant avatar -->
                        <div
                            v-if="item.role !== 'user'"
                            class="flex-shrink-0 w-8 h-8 rounded-full bg-primary/10 flex items-center justify-center mt-0.5"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                            </svg>
                        </div>

                        <!-- Bubble -->
                        <div
                            :class="[
                                'max-w-[75%] rounded-2xl px-4 py-3 text-sm whitespace-pre-wrap leading-relaxed',
                                item.role === 'user'
                                    ? 'bg-primary text-primary-foreground rounded-br-sm'
                                    : 'bg-muted text-foreground rounded-bl-sm border border-border/50',
                            ]"
                        >
                            {{ item.content }}
                        </div>

                        <!-- User avatar -->
                        <div
                            v-if="item.role === 'user'"
                            class="flex-shrink-0 w-8 h-8 rounded-full bg-primary flex items-center justify-center mt-0.5"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-primary-foreground" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                            </svg>
                        </div>
                    </div>

                    <!-- Thinking indicator -->
                    <div v-if="processing" class="flex gap-3 justify-start">
                        <div class="flex-shrink-0 w-8 h-8 rounded-full bg-primary/10 flex items-center justify-center">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-primary animate-spin" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                            </svg>
                        </div>
                        <div class="bg-muted border border-border/50 rounded-2xl rounded-bl-sm px-4 py-3">
                            <div class="flex gap-1 items-center h-5">
                                <span class="w-2 h-2 rounded-full bg-muted-foreground/50 animate-bounce [animation-delay:0ms]"></span>
                                <span class="w-2 h-2 rounded-full bg-muted-foreground/50 animate-bounce [animation-delay:150ms]"></span>
                                <span class="w-2 h-2 rounded-full bg-muted-foreground/50 animate-bounce [animation-delay:300ms]"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Error -->
                    <div v-if="fetchError" class="flex justify-center">
                        <div class="flex items-center gap-2 rounded-lg bg-destructive/10 border border-destructive/20 px-4 py-2 text-sm text-destructive">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                            {{ fetchError }}
                        </div>
                    </div>
                </template>

                <div ref="messagesEndRef" />
                </div>
            </div>

            <!-- Input area -->
            <div class="border-t border-sidebar-border/70 dark:border-sidebar-border bg-background px-4 py-3 shrink-0">
                <form @submit.prevent="sendMessage" class="relative flex items-end gap-2 rounded-2xl border border-border bg-muted/30 px-4 py-3 focus-within:border-primary/50 focus-within:ring-1 focus-within:ring-primary/20 transition-all">
                    <textarea
                        ref="textareaRef"
                        v-model="draftMessage"
                        rows="1"
                        @keydown="handleKeydown"
                        @input="autoResize"
                        class="flex-1 resize-none bg-transparent text-sm text-foreground placeholder:text-muted-foreground outline-none leading-relaxed max-h-[200px]"
                        placeholder="Message AI… (Enter to send, Shift+Enter for newline)"
                        :disabled="processing"
                    />
                    <button
                        type="submit"
                        :disabled="processing || !draftMessage.trim()"
                        :class="[
                            'flex-shrink-0 w-8 h-8 rounded-xl flex items-center justify-center transition-all',
                            draftMessage.trim() && !processing
                                ? 'bg-primary text-primary-foreground hover:bg-primary/90 shadow-sm'
                                : 'bg-muted text-muted-foreground cursor-not-allowed',
                        ]"
                    >
                        <svg v-if="!processing" xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M12 5l7 7-7 7" />
                        </svg>
                        <svg v-else xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                        </svg>
                    </button>
                </form>
                <p class="text-center text-[11px] text-muted-foreground mt-2">
                    Responses generated by a local Ollama model. Always verify important information.
                </p>
            </div>
        </div>
    </div>
</template>
