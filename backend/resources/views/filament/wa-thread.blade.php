@php
    $conversation = $getRecord();
    $messages = $conversation->messages()->get();
    $tz = config('app.display_timezone');
    $who = ['customer' => $conversation->displayName(), 'ai' => 'AI', 'team' => 'Tim (manusia)', 'system' => 'Otomatis'];
@endphp

<style>
    .pa-wa { display: flex; flex-direction: column; gap: .75rem; max-height: 36rem; overflow-y: auto; }
    .pa-wa-row { display: flex; flex-direction: column; gap: .25rem; max-width: 80%; }
    .pa-wa-row.is-out { align-self: flex-end; align-items: flex-end; }
    .pa-wa-meta { font-size: .75rem; color: var(--gray-500); }
    .pa-wa-bubble { padding: .5rem .75rem; border-radius: .5rem; background: var(--gray-100); white-space: pre-wrap; overflow-wrap: anywhere; }
    .dark .pa-wa-bubble { background: var(--gray-800); }
    .pa-wa-row.is-ai .pa-wa-bubble { background: var(--primary-50); }
    .dark .pa-wa-row.is-ai .pa-wa-bubble { background: var(--primary-950); }
    .pa-wa-row.is-team .pa-wa-bubble { background: var(--warning-50); }
    .dark .pa-wa-row.is-team .pa-wa-bubble { background: var(--warning-950); }
    .pa-wa-fail { color: var(--danger-600); }
    .dark .pa-wa-fail { color: var(--danger-400); }
</style>

<div class="pa-wa" wire:poll.15s>
    @forelse ($messages as $message)
        <div @class(['pa-wa-row', 'is-out' => ! $message->isInbound(), 'is-ai' => $message->sender === 'ai', 'is-team' => $message->sender === 'team'])>
            <span class="pa-wa-meta">
                {{ $who[$message->sender] ?? $message->sender }}
                · {{ ($message->sent_at ?? $message->created_at)->timezone($tz)->format('d M H:i') }}
                @if ($message->intent) · {{ $message->intent }} @endif
                @if ($message->status === 'failed') · <span class="pa-wa-fail">gagal terkirim: {{ $message->error }}</span> @endif
                @if ($message->status === 'queued') · menunggu terkirim @endif
                @if ($message->input_tokens + $message->cache_read_tokens + $message->cache_write_tokens > 0)
                    · {{ number_format($message->input_tokens + $message->cache_read_tokens + $message->cache_write_tokens) }} token masuk, {{ number_format($message->output_tokens) }} keluar
                @endif
            </span>
            <div class="pa-wa-bubble">{{ $message->body ?: '[' . $message->type . ']' }}@if ($message->media_url && str_starts_with($message->media_url, 'https://')) <a href="{{ $message->media_url }}" target="_blank" rel="noopener noreferrer">buka berkas</a>@endif</div>
        </div>
    @empty
        <p class="pa-wa-meta">Belum ada pesan.</p>
    @endforelse
</div>
