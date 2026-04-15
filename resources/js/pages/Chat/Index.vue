<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import apiChatController from '@/actions/App/Http/Controllers/Api/ChatController';
import { computed, nextTick, onMounted, ref } from 'vue';

type ChatMessage = {
    id?: number;
    role: 'system' | 'user' | 'assistant';
    content: string;
    attached_file?: string | null;
    created_at?: string;
};

type Conversation = {
    id: number;
    title: string;
    messages?: ChatMessage[];
    updated_at?: string;
};

function getCsrfToken() {
    const match = document.cookie.match(new RegExp('(^|;\\s*)XSRF-TOKEN=([^;]*)'));
    return match ? decodeURIComponent(match[2]) : null;
}

async function apiFetch(url: string, options: RequestInit = {}) {
    const headers = new Headers(options.headers || {});
    headers.set('Accept', 'application/json');

    const csrfToken = getCsrfToken();
    if (csrfToken) {
        headers.set('X-XSRF-TOKEN', csrfToken);
    }

    if (options.body && !headers.has('Content-Type')) {
        headers.set('Content-Type', 'application/json');
    }

    const response = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
    });

    const contentType = response.headers.get('content-type') || '';
    const isJson = contentType.includes('application/json');

    if (!response.ok) {
        const errorData = isJson ? await response.json() : null;
        throw new Error(errorData?.error || errorData?.message || `API Error: ${response.status}`);
    }

    if (response.status === 204) {
        return null;
    }

    return isJson ? await response.json() : null;
}

const conversations = ref<Conversation[]>([]);
const activeId = ref<number | null>(null);
const sidebarOpen = ref(true);

const messages = ref<ChatMessage[]>([]);
const processing = ref(false);
const isStreaming = ref(false);
const isTyping = ref(false);
const fetchError = ref<string | null>(null);

const activeConversation = computed(() =>
    conversations.value.find((c) => c.id === activeId.value) ?? null,
);

const draftMessage = ref('');
const messagesEndRef = ref<HTMLElement | null>(null);
const textareaRef = ref<HTMLTextAreaElement | null>(null);
const fileInputRef = ref<HTMLInputElement | null>(null);
const attachedFile = ref<File | null>(null);

function handleFileChange(event: Event) {
    const target = event.target as HTMLInputElement;
    if (target.files && target.files.length > 0) {
        attachedFile.value = target.files[0];
    }
}

function removeFile() {
    attachedFile.value = null;
    if (fileInputRef.value) {
        fileInputRef.value.value = '';
    }
}

onMounted(async () => {
    try {
        const data = await apiFetch(apiChatController.index.url());
        conversations.value = data ?? [];

        if (conversations.value.length > 0) {
            await selectConversation(conversations.value[0].id);
        }
    } catch (e: any) {
        fetchError.value = e.message || 'Failed to load conversations.';
    }
});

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
    messages.value = [];

    try {
        const data = await apiFetch(apiChatController.showMessages.url({ conversation: id }));
        messages.value = data ?? [];
        scrollToBottom();
    } catch (e: any) {
        fetchError.value = e.message || 'Failed to load messages.';
    }
}

async function deleteConversation(id: number) {
    try {
        await apiFetch(apiChatController.destroy.url({ conversation: id }), {
            method: 'DELETE',
        });

        conversations.value = conversations.value.filter((c) => c.id !== id);

        if (activeId.value === id) {
            if (conversations.value.length > 0) {
                await selectConversation(conversations.value[0].id);
            } else {
                await newConversation();
            }
        }
    } catch (e: any) {
        fetchError.value = e.message || 'Failed to delete conversation.';
    }
}

function scrollToBottom() {
    nextTick(() => {
        messagesEndRef.value?.scrollIntoView({ behavior: 'smooth' });
    });
}

async function sendMessage() {
    const text = draftMessage.value.trim();
    if ((!text && !attachedFile.value) || processing.value) return;

    processing.value = true;
    isStreaming.value = false;
    isTyping.value = false;
    fetchError.value = null;
    draftMessage.value = '';

    if (textareaRef.value) {
        textareaRef.value.style.height = 'auto';
    }

    try {
        let currentConvId = activeId.value;

        if (!currentConvId) {
            const title = text.slice(0, 48) + (text.length > 48 ? '…' : '');
            const newConv = await apiFetch(apiChatController.store.url(), {
                method: 'POST',
                body: JSON.stringify({ title }),
            });

            conversations.value.unshift(newConv);
            activeId.value = newConv.id;
            currentConvId = newConv.id;
        }

        const userMsg = { role: 'user', content: text, attached_file: attachedFile.value?.name };
        // as ChatMessage is defined, we can cast it
        messages.value.push(userMsg as ChatMessage);
        scrollToBottom();

        const headers = new Headers({
            'Accept': 'text/event-stream',
        });
        
        const csrfToken = getCsrfToken();
        if (csrfToken) headers.set('X-XSRF-TOKEN', csrfToken);

        let bodyPayload: BodyInit;
        if (attachedFile.value) {
            const formData = new FormData();
            if (text) formData.append('content', text);
            formData.append('file', attachedFile.value);
            bodyPayload = formData;
        } else {
            headers.set('Content-Type', 'application/json');
            bodyPayload = JSON.stringify({ content: text });
        }
        
        removeFile();

        const response = await fetch(apiChatController.storeMessage.url({ conversation: currentConvId }), {
            method: 'POST',
            headers,
            credentials: 'same-origin',
            body: bodyPayload,
        });

        if (!response.ok || !response.body) {
            throw new Error(`API Error: ${response.status}`);
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let buffer = '';
        
        let typeQueue = '';
        let assistantMessageObj: any = null;

        const processTypeQueue = () => {
            if (typeQueue.length === 0) {
                isTyping.value = false;
                return;
            }
            
            isTyping.value = true;
            let charsToTake = 1;
            if (typeQueue.length > 30) charsToTake = 2;
            if (typeQueue.length > 80) charsToTake = 4;

            const nextStr = typeQueue.substring(0, charsToTake);
            typeQueue = typeQueue.substring(charsToTake);

            if (!assistantMessageObj) {
                messages.value.push({ role: 'assistant', content: nextStr });
                assistantMessageObj = messages.value[messages.value.length - 1];
            } else {
                assistantMessageObj.content += nextStr;
            }

            scrollToBottom();
            requestAnimationFrame(processTypeQueue);
        };

        while (true) {
            const { done, value } = await reader.read();
            if (done) break;

            buffer += decoder.decode(value, { stream: true });
            
            let boundary = buffer.indexOf('\n\n');
            while (boundary !== -1) {
                let chunkStr = buffer.substring(0, boundary);
                buffer = buffer.substring(boundary + 2);
                
                if (chunkStr.startsWith('data: ')) {
                    try {
                        const data = JSON.parse(chunkStr.slice(6));
                        
                        if (data.type === 'user_message') {
                            messages.value[messages.value.length - 1] = data.message;
                        } else if (data.type === 'chunk') {
                            isStreaming.value = true;
                            typeQueue += data.content;
                            if (!isTyping.value) {
                                requestAnimationFrame(processTypeQueue);
                            }
                        } else if (data.type === 'done') {
                            // Ensure the object exists in case it was a completely empty response
                            if (!assistantMessageObj) {
                                messages.value.push({ role: 'assistant', content: '' });
                                assistantMessageObj = messages.value[messages.value.length - 1];
                            }
                            assistantMessageObj.id = data.message.id;
                            
                            conversations.value = conversations.value.map((conversation) =>
                                conversation.id === currentConvId
                                    ? {
                                          ...conversation,
                                          title:
                                              conversation.title === 'New Chat'
                                                  ? text.slice(0, 48) + (text.length > 48 ? '…' : '')
                                                  : conversation.title,
                                          updated_at: new Date().toISOString(),
                                      }
                                    : conversation,
                            );
                        } else if (data.type === 'error') {
                            throw new Error(data.error);
                        }
                    } catch (e: any) {
                        if (e.message) console.error("Parse Error:", e.message);
                    }
                }
                boundary = buffer.indexOf('\n\n');
            }
        }
    } catch (e: any) {
        fetchError.value = e.message || 'Failed to send message.';
    } finally {
        isStreaming.value = false;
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

    <div class="flex h-full flex-1 min-h-0 flex-row overflow-hidden">
        <aside
            :class="[
                'flex flex-col border-r border-sidebar-border/70 bg-sidebar transition-all duration-300 dark:border-sidebar-border',
                sidebarOpen ? 'w-64' : 'w-0 overflow-hidden border-r-0',
            ]"
        >
            <div class="flex items-center justify-between border-b border-sidebar-border/70 px-3 py-3 dark:border-sidebar-border">
                <span class="whitespace-nowrap text-sm font-semibold tracking-wide text-sidebar-foreground">
                    Conversations
                </span>

                <button
                    @click="newConversation"
                    title="New chat"
                    class="flex h-7 w-7 items-center justify-center rounded-lg text-sidebar-foreground/70 transition-colors hover:bg-sidebar-accent hover:text-sidebar-foreground"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                    </svg>
                </button>
            </div>

            <div class="flex-1 space-y-0.5 overflow-y-auto px-2 py-2">
                <div v-if="conversations.length === 0" class="px-2 py-6 text-center text-xs text-sidebar-foreground/50">
                    No conversations yet.<br />
                    Start a new chat!
                </div>

                <button
                    v-for="conv in conversations"
                    :key="conv.id"
                    @click="selectConversation(conv.id)"
                    :class="[
                        'group relative flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors',
                        conv.id === activeId
                            ? 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'
                            : 'text-sidebar-foreground/80 hover:bg-sidebar-accent/60 hover:text-sidebar-foreground',
                    ]"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 shrink-0 opacity-60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                    </svg>

                    <span class="flex-1 truncate text-xs">{{ conv.title }}</span>
                    <span class="shrink-0 text-[10px] opacity-40">{{ formatTime(conv.updated_at) }}</span>

                    <button
                        @click.stop="deleteConversation(conv.id)"
                        class="absolute right-2 hidden h-5 w-5 items-center justify-center rounded text-sidebar-foreground/50 transition-colors hover:bg-destructive/20 hover:text-destructive group-hover:flex"
                        title="Delete"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </button>
            </div>
        </aside>

        <div class="flex min-w-0 flex-1 flex-col bg-background">
            <div class="z-10 flex shrink-0 items-center gap-2 border-b border-sidebar-border/70 bg-background px-4 py-2.5 dark:border-sidebar-border">
                <button
                    @click="sidebarOpen = !sidebarOpen"
                    class="flex h-8 w-8 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    :title="sidebarOpen ? 'Hide sidebar' : 'Show sidebar'"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                </button>

                <h1 class="truncate text-sm font-semibold text-foreground">
                    {{ activeConversation?.title ?? 'Local AI Chat' }}
                </h1>

                <span class="ml-auto hidden text-xs text-muted-foreground sm:inline">Powered by Ollama</span>

                <button
                    @click="newConversation"
                    class="ml-2 flex items-center gap-1.5 rounded-lg border border-border px-2.5 py-1.5 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                    </svg>
                    New Chat
                </button>
            </div>

            <div class="relative flex-1 min-h-0">
                <div class="absolute inset-0 space-y-6 overflow-y-auto px-4 py-6">
                    <div
                        v-if="messages.length === 0 && !processing"
                        class="flex h-full flex-col items-center justify-center gap-4 text-center"
                    >
                        <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary/10">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                            </svg>
                        </div>

                        <div>
                            <p class="text-lg font-semibold text-foreground">How can I help you?</p>
                            <p class="mt-1 text-sm text-muted-foreground">Start a conversation with your local AI model.</p>
                        </div>

                        <div class="mt-2 grid w-full max-w-md grid-cols-1 gap-2 sm:grid-cols-2">
                            <button
                                v-for="prompt in ['Explain a concept to me', 'Help me write something', 'Debug my code', 'Summarize a topic']"
                                :key="prompt"
                                @click="draftMessage = prompt"
                                class="rounded-xl border border-border px-3 py-2.5 text-left text-sm text-foreground transition-colors hover:bg-muted"
                            >
                                {{ prompt }}
                            </button>
                        </div>
                    </div>

                    <template v-else>
                        <div
                            v-for="(item, index) in messages"
                            :key="index"
                            :class="['flex gap-3', item.role === 'user' ? 'justify-end' : 'justify-start']"
                        >
                            <div
                                v-if="item.role !== 'user'"
                                class="mt-0.5 flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-primary/10"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                                </svg>
                            </div>

                            <div
                                :class="[
                                    'max-w-[75%] whitespace-pre-wrap rounded-2xl px-4 py-3 text-sm leading-relaxed relative',
                                    item.role === 'user'
                                        ? 'rounded-br-sm bg-primary text-primary-foreground'
                                        : 'rounded-bl-sm border border-border/50 bg-muted text-foreground',
                                ]"
                            >
                                <div v-if="item.attached_file" class="mb-2 flex items-center gap-2 rounded-lg bg-black/10 px-3 py-2 text-xs">
                                     <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13" />
                                    </svg>
                                    {{ item.attached_file }}
                                </div>
                                <span>{{ item.content }}</span><span v-if="item.role === 'assistant' && index === messages.length - 1 && (isTyping || isStreaming)" class="inline-block w-[2px] h-[1.1em] ml-0.5 bg-current align-text-bottom animate-cursor-blink shrink-0"></span>
                            </div>

                            <div
                                v-if="item.role === 'user'"
                                class="mt-0.5 flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-primary"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-primary-foreground" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                </svg>
                            </div>
                        </div>

                        <div v-if="processing && !isStreaming" class="flex justify-start gap-3">
                            <div class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-primary/10">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 animate-spin text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                </svg>
                            </div>

                            <div class="rounded-2xl rounded-bl-sm border border-border/50 bg-muted px-4 py-3">
                                <div class="flex h-5 items-center gap-1">
                                    <span class="h-2 w-2 animate-bounce rounded-full bg-muted-foreground/50 [animation-delay:0ms]"></span>
                                    <span class="h-2 w-2 animate-bounce rounded-full bg-muted-foreground/50 [animation-delay:150ms]"></span>
                                    <span class="h-2 w-2 animate-bounce rounded-full bg-muted-foreground/50 [animation-delay:300ms]"></span>
                                </div>
                            </div>
                        </div>

                        <div v-if="fetchError" class="flex justify-center">
                            <div class="flex items-center gap-2 rounded-lg border border-destructive/20 bg-destructive/10 px-4 py-2 text-sm text-destructive">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                </svg>
                                {{ fetchError }}
                            </div>
                        </div>
                    </template>

                    <div ref="messagesEndRef" />
                </div>
            </div>

            <div class="shrink-0 border-t border-sidebar-border/70 bg-background px-4 py-3 dark:border-sidebar-border">
                <div v-if="attachedFile" class="mb-3 flex items-center gap-2 rounded-xl border border-border bg-muted/50 px-3 py-2 w-max">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 text-emerald-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    <span class="text-sm text-foreground max-w-[200px] truncate">{{ attachedFile.name }}</span>
                    <button @click="removeFile" type="button" class="ml-2 rounded-full p-1 text-muted-foreground hover:bg-foreground/10 hover:text-foreground transition-colors">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form
                    @submit.prevent="sendMessage"
                    class="relative flex items-end gap-2 rounded-2xl border border-border bg-muted/30 px-4 py-3 transition-all focus-within:border-primary/50 focus-within:ring-1 focus-within:ring-primary/20"
                >
                    <input type="file" ref="fileInputRef" accept=".pdf,.txt" @change="handleFileChange" class="hidden" />
                    
                    <button
                        type="button"
                        @click="() => fileInputRef?.click()"
                        class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-xl text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13" />
                        </svg>
                    </button>
                    <textarea
                        ref="textareaRef"
                        v-model="draftMessage"
                        rows="1"
                        @keydown="handleKeydown"
                        @input="autoResize"
                        class="max-h-[200px] flex-1 resize-none bg-transparent text-sm leading-relaxed text-foreground outline-none placeholder:text-muted-foreground"
                        placeholder="Message AI… (Enter to send, Shift+Enter for newline)"
                        :disabled="processing"
                    />

                    <button
                        type="submit"
                        :disabled="processing || (!draftMessage.trim() && !attachedFile)"
                        :class="[
                            'flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-xl transition-all',
                            (draftMessage.trim() || attachedFile) && !processing
                                ? 'bg-primary text-primary-foreground shadow-sm hover:bg-primary/90'
                                : 'cursor-not-allowed bg-muted text-muted-foreground',
                        ]"
                    >
                        <svg v-if="!processing" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M12 5l7 7-7 7" />
                        </svg>

                        <svg v-else xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                        </svg>
                    </button>
                </form>

                <p class="mt-2 text-center text-[11px] text-muted-foreground">
                    Responses generated by a local Ollama model. Always verify important information.
                </p>
            </div>
        </div>
    </div>
</template>

<style scoped>
@keyframes cursor-blink {
    0%, 100% { opacity: 1; }
    50% { opacity: 0; }
}
.animate-cursor-blink {
    animation: cursor-blink 1s step-end infinite;
}
</style>