<x-filament-panels::page>
    @php($messages = $this->messages())
    @php($pending = $this->waiting())
    @php($rooms = $this->rooms())
    @php($current = $rooms->firstWhere('id', $this->conversationId))

    <style>
        .pa-ai { display: flex; flex-direction: column; gap: 1.25rem; max-width: 52rem; }
        .pa-ai-log { display: flex; flex-direction: column; gap: 1rem; }
        .pa-ai-turn { display: flex; flex-direction: column; gap: .375rem; }
        .pa-ai-who { font-size: .75rem; font-weight: 600; letter-spacing: .02em; color: var(--gray-500); }
        .pa-ai-q { align-self: flex-end; max-width: 85%; padding: .625rem .875rem; border-radius: .5rem; background: var(--gray-100); white-space: pre-wrap; }
        .dark .pa-ai-q { background: var(--gray-800); }
        .pa-ai-a { line-height: 1.65; }
        .pa-ai-a p, .pa-ai-a ul, .pa-ai-a ol, .pa-ai-a table { margin: 0 0 .75rem; }
        .pa-ai-a ul { list-style: disc; padding-left: 1.25rem; }
        .pa-ai-a ol { list-style: decimal; padding-left: 1.25rem; }
        .pa-ai-a table { border-collapse: collapse; font-size: .875rem; display: block; overflow-x: auto; }
        .pa-ai-a th, .pa-ai-a td { border-bottom: 1px solid var(--gray-200); padding: .375rem .75rem .375rem 0; text-align: left; }
        .dark .pa-ai-a th, .dark .pa-ai-a td { border-color: var(--gray-700); }
        .pa-ai-muted { color: var(--gray-500); font-size: .875rem; }
        .pa-ai-error { color: var(--danger-600); font-size: .875rem; }
        .dark .pa-ai-error { color: var(--danger-400); }
        .pa-ai-chips { display: flex; flex-wrap: wrap; gap: .5rem; }
        .pa-ai-form { display: flex; flex-direction: column; gap: .75rem; border-top: 1px solid var(--gray-200); padding-top: 1rem; }
        .dark .pa-ai-form { border-color: var(--gray-700); }
        .pa-ai-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; }
        .pa-ai-title { font-size: 1rem; font-weight: 600; line-height: 1.4; overflow-wrap: anywhere; }
        /* Rooms: a column beside the chat from 1024px, a collapsible list above it on smaller screens. */
        .pa-ai-shell { display: grid; gap: 1.5rem; align-items: start; }
        @media (min-width: 1024px) { .pa-ai-shell { grid-template-columns: 17rem minmax(0, 1fr); } .pa-ai-rooms { position: sticky; top: 5rem; } }
        .pa-ai-rooms { border: 1px solid var(--gray-200); border-radius: .75rem; }
        .dark .pa-ai-rooms { border-color: var(--gray-700); }
        .pa-ai-rooms > summary { display: flex; align-items: center; justify-content: space-between; min-height: 2.75rem; padding: .5rem 1rem; font-weight: 600; cursor: pointer; list-style: none; }
        .pa-ai-rooms > summary::-webkit-details-marker { display: none; }
        .pa-ai-rooms > summary::after { content: '+'; font-size: 1.125rem; color: var(--gray-500); }
        .pa-ai-rooms[open] > summary::after { content: '\2212'; }
        .pa-ai-rooms-body { display: flex; flex-direction: column; gap: .75rem; padding: 0 .75rem .75rem; }
        .pa-ai-room-list { display: flex; flex-direction: column; gap: .25rem; max-height: 60vh; overflow-y: auto; }
        .pa-ai-room { border-radius: .5rem; }
        .pa-ai-room.is-active { background: var(--gray-100); }
        .dark .pa-ai-room.is-active { background: var(--gray-800); }
        .pa-ai-room-open { display: flex; flex-direction: column; align-items: flex-start; gap: .125rem; width: 100%; min-height: 2.75rem; padding: .5rem .625rem; text-align: left; border-radius: .5rem; cursor: pointer; }
        .pa-ai-room-open:hover { background: var(--gray-50); }
        .dark .pa-ai-room-open:hover { background: var(--gray-800); }
        .pa-ai-room.is-active .pa-ai-room-open:hover { background: transparent; }
        .pa-ai-room-title { font-size: .875rem; line-height: 1.35; overflow-wrap: anywhere; }
        .pa-ai-room.is-active .pa-ai-room-title { font-weight: 700; }
        .pa-ai-room-actions, .pa-ai-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: 0 .625rem .625rem; }
        .pa-ai-confirm p { width: 100%; font-size: .8125rem; }
        .pa-ai-rename { display: flex; flex-direction: column; gap: .375rem; padding: .5rem .625rem .625rem; }
        .pa-ai-by { font-size: .75rem; color: var(--gray-500); }
        .pa-ai-providers { display: inline-flex; gap: .25rem; padding: .25rem; border-radius: .625rem; background: var(--gray-100); }
        .dark .pa-ai-providers { background: var(--gray-800); }
        .pa-ai-guide { border: 1px solid var(--gray-200); border-radius: .75rem; }
        .dark .pa-ai-guide { border-color: var(--gray-700); }
        .pa-ai-guide > summary { display: flex; align-items: center; justify-content: space-between; min-height: 2.75rem; padding: .5rem 1rem; font-weight: 600; cursor: pointer; list-style: none; }
        .pa-ai-guide > summary::-webkit-details-marker { display: none; }
        .pa-ai-guide > summary::after { content: '+'; font-size: 1.125rem; color: var(--gray-500); }
        .pa-ai-guide[open] > summary::after { content: '\2212'; }
        .pa-ai-guide-body { display: grid; gap: 1rem; padding: 0 1rem 1rem; font-size: .875rem; line-height: 1.6; }
        @media (min-width: 768px) { .pa-ai-guide-body { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        .pa-ai-guide h3 { font-weight: 600; margin-bottom: .375rem; }
        .pa-ai-guide ol { list-style: decimal; padding-left: 1.125rem; display: grid; gap: .25rem; }
    </style>

    <div class="pa-ai-shell">
    {{-- wire:ignore.self keeps the open/closed state the browser set across Livewire updates. --}}
    <details class="pa-ai-rooms" wire:ignore.self x-data x-init="if (window.matchMedia('(min-width: 1024px)').matches) $el.open = true">
        <summary>Riwayat chat ({{ $rooms->where('messages_count', '>', 0)->count() }})</summary>
        <div class="pa-ai-rooms-body">
            <x-filament::button color="gray" size="sm" icon="heroicon-o-plus" wire:click="newConversation">Chat baru</x-filament::button>
            @if ($rooms->where('messages_count', '>', 0)->isEmpty())
                <p class="pa-ai-muted" style="padding: 0 .25rem">Belum ada chat. Tulis pertanyaan pertama di samping.</p>
            @endif
            <ul class="pa-ai-room-list">
                @foreach ($rooms as $room)
                    @php($active = $room->id === $this->conversationId)
                    <li class="pa-ai-room {{ $active ? 'is-active' : '' }}" wire:key="room-{{ $room->id }}">
                        @if ($this->renamingId === $room->id)
                            <form wire:submit="saveRename" class="pa-ai-rename">
                                <label for="pa-ai-rename" class="pa-ai-who">Nama chat</label>
                                <x-filament::input.wrapper :valid="! $errors->has('renameTitle')">
                                    <x-filament::input id="pa-ai-rename" wire:model="renameTitle" maxlength="80" x-init="$el.focus(); $el.select()" x-on:keydown.escape.prevent="$wire.cancelRename()" />
                                </x-filament::input.wrapper>
                                @error('renameTitle') <p class="pa-ai-error">{{ $message }}</p> @enderror
                                <div style="display: flex; gap: .5rem">
                                    <x-filament::button size="xs" type="submit">Simpan</x-filament::button>
                                    <x-filament::button size="xs" color="gray" wire:click="cancelRename">Batal</x-filament::button>
                                </div>
                            </form>
                        @else
                            <button type="button" class="pa-ai-room-open" wire:click="open({{ $room->id }})" @if ($active) aria-current="true" @endif>
                                <span class="pa-ai-room-title">{{ $room->title ?: 'Chat baru' }}</span>
                                <span class="pa-ai-muted" style="font-size: .75rem">{{ $room->messages_count ? $room->updated_at->locale('id')->diffForHumans() : 'Belum ada pertanyaan' }}</span>
                            </button>
                            @if ($active && $room->messages_count)
                                @if ($this->deletingId === $room->id)
                                    <div class="pa-ai-confirm" role="alert">
                                        <p>Hapus chat ini? Isinya tidak bisa dibuka lagi.</p>
                                        <x-filament::button size="xs" color="danger" wire:click="delete({{ $room->id }})">Hapus</x-filament::button>
                                        <x-filament::button size="xs" color="gray" wire:click="cancelRename">Batal</x-filament::button>
                                    </div>
                                @else
                                    <div class="pa-ai-room-actions">
                                        <x-filament::link tag="button" size="sm" color="gray" wire:click="startRename({{ $room->id }})">Ubah nama</x-filament::link>
                                        <x-filament::link tag="button" size="sm" color="danger" wire:click="askDelete({{ $room->id }})">Hapus</x-filament::link>
                                    </div>
                                @endif
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </details>

    <div class="pa-ai" @if ($pending) wire:poll.2s @endif>
        @if ($messages->isNotEmpty())
            <h2 class="pa-ai-title">{{ $current?->title ?: 'Chat baru' }}</h2>
        @endif
        @unless ($this->enabled())
            <x-filament::callout color="warning" heading="AI belum aktif">
                <x-slot name="description">Isi ANTHROPIC_API_KEY di .env server, atau kunci dan model GPT di Pengaturan, AI Pitcar Academy.</x-slot>
            </x-filament::callout>
        @endunless

        <details class="pa-ai-guide" wire:ignore.self @if ($messages->isEmpty()) open @endif>
            <summary>Panduan dan tutorial</summary>
            <div class="pa-ai-guide-body">
                <section>
                    <h3>Bertanya data</h3>
                    <ol>
                        <li>Pilih Claude atau GPT di atas kotak pertanyaan, bila keduanya aktif.</li>
                        <li>Tulis pertanyaan dengan rentang waktunya, misalnya "penjualan 7 hari terakhir dibanding minggu sebelumnya".</li>
                        <li>Tekan Tanya. Jawaban muncul sendiri dalam 10 sampai 40 detik.</li>
                        <li>Pakai Chat baru untuk topik lain supaya AI tidak tercampur konteks lama.</li>
                    </ol>
                </section>
                <section>
                    <h3>Membuat poster dan motion</h3>
                    <ol>
                        <li>Poster: sebutkan kelas, ukuran (persegi, potret, atau lanskap), dan suasana foto, misalnya "mekanik memeriksa AC mobil". Poster muncul sekitar satu menit kemudian.</li>
                        <li>Motion: sebutkan kelas, format (Reels atau Story 9:16, feed 4:5, persegi 1:1), latar (malam, kertas, atau merah), dan ajakan.</li>
                        <li>AI mengambil nama kelas, harga, dan voucher dari data, lalu menulis caption di bawah judul Caption. Situs atau nomor WhatsApp hanya tampil bila kamu menyebutnya.</li>
                        <li>Minta perubahan dengan bahasa biasa, misalnya "ganti fotonya bengkel malam" atau "adegan kedua lebih singkat".</li>
                    </ol>
                </section>
                <section>
                    <h3>Memutar dan mengunduh</h3>
                    <ol>
                        <li>Periksa ejaan teks dan harga di poster. Bila salah, tekan Buat ulang atau minta poster baru dengan teks yang benar.</li>
                        <li>Poster: tekan Unduh PNG. Wordmark Pitcar Academy sudah tertempel di pojok kiri bawah.</li>
                        <li>Motion: pakai Jeda untuk memilih adegan, lalu Unduh PNG untuk gambar diam, atau Unduh MP4 untuk videonya.</li>
                        <li>Unggah ke Instagram atau TikTok, lalu tempel caption dari jawaban.</li>
                        <li>Pakai Chrome, Edge, atau Safari versi terbaru.</li>
                    </ol>
                </section>
            </div>
        </details>

        @if ($messages->isEmpty())
            <div class="pa-ai-turn">
                <p class="pa-ai-muted">Contoh pertanyaan:</p>
                <div class="pa-ai-chips">
                    @foreach ($this->suggestions() as $suggestion)
                        <x-filament::button color="gray" size="sm" wire:click="suggest({{ $loop->index }})" :disabled="! $this->enabled()">{{ $suggestion }}</x-filament::button>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="pa-ai-log" aria-live="polite">
            @foreach ($messages as $message)
                @if ($message->role === 'user')
                    <div class="pa-ai-turn">
                        <span class="pa-ai-who" style="align-self: flex-end">Kamu</span>
                        <div class="pa-ai-q">{{ $message->content }}</div>
                    </div>
                @else
                    <div class="pa-ai-turn">
                        <span class="pa-ai-who">AI Pitcar Academy</span>
                        @if ($message->status === \App\Models\AiMessage::PENDING)
                            <div class="pa-ai-muted" style="display: flex; align-items: center; gap: .5rem">
                                <x-filament::loading-indicator class="h-4 w-4" />
                                Membaca data dan menyusun jawaban{{ $message->provider ? ' dengan '.\App\Services\Ai\AiSettings::label($message->provider) : '' }}. Biasanya 10 sampai 40 detik.
                            </div>
                        @elseif ($message->status === \App\Models\AiMessage::FAILED)
                            <p class="pa-ai-error">Jawaban gagal dibuat{{ $message->error ? ': '.$message->error : '.' }}</p>
                            <div><x-filament::button color="gray" size="sm" wire:click="retry({{ $message->id }})">Tanya ulang</x-filament::button></div>
                        @else
                            @if ($message->motion)
                                <div wire:ignore wire:key="motion-{{ $message->id }}" data-pa-motion="{{ json_encode($message->motion, JSON_UNESCAPED_UNICODE) }}">
                                    <p class="pa-ai-muted">Memuat motion {{ \App\Filament\Pages\AiAssistant::motionSeconds($message->motion) }} detik: {{ \App\Filament\Pages\AiAssistant::motionWords($message->motion) }}</p>
                                </div>
                            @endif
                            @foreach ($message->images as $image)
                                @if ($image->status === \App\Models\AiImage::DONE)
                                    @php([$w, $h] = $image->dimensions())
                                    <div wire:ignore wire:key="poster-{{ $image->id }}" data-pa-poster="{{ json_encode(['src' => route('ai-images.show', $image), 'logo' => $image->use_logo, 'width' => $w, 'height' => $h, 'name' => 'poster-pitcar-academy-'.$image->id, 'text' => $image->text_in_image ?: 'Poster Pitcar Academy'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
                                        <p class="pa-ai-muted">Memuat poster: {{ $image->text_in_image }}</p>
                                    </div>
                                @elseif ($image->waiting())
                                    <div class="pa-ai-muted" style="display: flex; align-items: center; gap: .5rem">
                                        <x-filament::loading-indicator class="h-4 w-4" />
                                        Membuat poster{{ $image->text_in_image ? ' "'.$image->text_in_image.'"' : '' }}. Biasanya sekitar satu menit.
                                    </div>
                                @else
                                    <p class="pa-ai-error">Poster gagal dibuat{{ $image->error ? ': '.$image->error : '.' }}</p>
                                    @if ($this->posterReady())
                                        <div><x-filament::button color="gray" size="sm" wire:click="retryImage({{ $image->id }})">Buat ulang</x-filament::button></div>
                                    @endif
                                @endif
                            @endforeach
                            <div class="pa-ai-a">{!! \App\Filament\Pages\AiAssistant::html($message->content) !!}</div>
                            @if ($by = \App\Filament\Pages\AiAssistant::answeredBy($message))
                                <span class="pa-ai-by">{{ $by }}</span>
                            @endif
                        @endif
                    </div>
                @endif
            @endforeach
        </div>

        <form wire:submit="ask" class="pa-ai-form">
            @php($options = $this->providerOptions())
            @if (count($options) > 1)
                <div class="pa-ai-row" style="justify-content: flex-start">
                    <span class="pa-ai-who" id="pa-ai-provider-label">Dijawab oleh</span>
                    <div class="pa-ai-providers" role="radiogroup" aria-labelledby="pa-ai-provider-label">
                        @foreach ($options as $key => $label)
                            <x-filament::button size="sm" :color="$this->provider === $key ? 'primary' : 'gray'" :outlined="$this->provider !== $key" role="radio" aria-checked="{{ $this->provider === $key ? 'true' : 'false' }}" wire:click="$set('provider', '{{ $key }}')">{{ $label }}</x-filament::button>
                        @endforeach
                    </div>
                </div>
            @endif
            <label for="pa-ai-question" class="pa-ai-who">Pertanyaan</label>
            <x-filament::input.wrapper :valid="! $errors->has('question')">
                <textarea id="pa-ai-question" wire:model="question" rows="3" maxlength="4000"
                    class="fi-input block w-full"
                    style="width: 100%; resize: vertical; min-height: 5rem; padding: .625rem .75rem"
                    placeholder="Misalnya: berapa penjualan bulan ini, atau buat motion Reels promosi kelas AC"
                    x-on:keydown.meta.enter="$wire.ask()" x-on:keydown.ctrl.enter="$wire.ask()"
                    @disabled($pending || ! $this->enabled())></textarea>
            </x-filament::input.wrapper>
            @error('question') <p class="pa-ai-error">{{ $message }}</p> @enderror
            <div class="pa-ai-row">
                <span class="pa-ai-muted">Ctrl/Cmd + Enter untuk mengirim.</span>
                <div style="display: flex; gap: .5rem">
                    @if ($messages->isNotEmpty())
                        <x-filament::button color="gray" wire:click="newConversation">Chat baru</x-filament::button>
                    @endif
                    <x-filament::button type="submit" :disabled="$pending || ! $this->enabled()">Tanya</x-filament::button>
                </div>
            </div>
        </form>
    </div>
    </div>
</x-filament-panels::page>
