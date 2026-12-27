<?php

namespace App\Filament\Pages;

use App\Jobs\AnswerAdminQuestion;
use App\Jobs\GenerateAiImage;
use App\Models\AiConversation;
use App\Models\AiImage;
use App\Models\AiMessage;
use App\Services\Ai\AdminAssistant;
use App\Services\Ai\AiSettings;
use App\Services\Ai\MotionPlan;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Chat with AI Pitcar Academy about the business, with Claude or GPT picked
 * per question. The answer is written on the queue worker; the page polls
 * until it lands. An answer can carry a promo motion, drawn and exported to
 * MP4 in the browser by /js/motion/admin.js, and posters from the OpenAI
 * image model, made on the worker; the page polls until they are done. Each admin keeps several chats
 * ("rooms"), listed beside the open one, that can be renamed or deleted.
 */
class AiAssistant extends Page
{
    protected static ?string $title = 'AI Pitcar Academy';

    protected static ?string $slug = 'ai-pitcar-academy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Kelas online';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.ai-assistant';

    public string $question = '';

    public ?int $conversationId = null;

    public ?int $renamingId = null;

    public string $renameTitle = '';

    public ?int $deletingId = null;

    public ?string $provider = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->seesAllLeads() ?? false;
    }

    public function mount(): void
    {
        $this->conversationId = AdminAssistant::conversationFor(auth()->id())->id;
        $this->provider = app(AdminAssistant::class)->provider();
    }

    /** @return array<string, string> Claude and GPT, when each has a key */
    public function providerOptions(): array
    {
        return array_intersect_key(AiSettings::PROVIDERS, array_flip(app(AdminAssistant::class)->providers()));
    }

    public static function answeredBy(AiMessage $message): ?string
    {
        return $message->provider ? 'Dijawab '.AiSettings::label($message->provider).($message->model ? ' · '.$message->model : '') : null;
    }

    public static function motionSeconds(array $motion): string
    {
        return str_replace('.', ',', (string) MotionPlan::seconds($motion));
    }

    public static function motionWords(array $motion): string
    {
        return MotionPlan::words($motion);
    }

    public function getSubheading(): ?string
    {
        return 'Tanya soal penjualan, iklan, siswa, diskusi, dan masukan, atau minta poster dan motion promosi kelas. AI hanya membaca data; perubahan tetap dilakukan di menu admin.';
    }

    public function posterReady(): bool
    {
        return AiSettings::imageReady();
    }

    /** A failed poster is made again with the same brief. */
    public function retryImage(int $id): void
    {
        $image = AiImage::whereKey($id)->where('status', AiImage::FAILED)
            ->whereHas('message', fn ($q) => $q->where('conversation_id', $this->conversationId))->first();

        if ($image && AiSettings::imageReady()) {
            $image->update(['status' => AiImage::QUEUED, 'error' => null, 'created_at' => now()]);
            GenerateAiImage::dispatch($image->id);
        }
    }

    /** Answers or posters still being made keep the page polling. */
    public function waiting(): bool
    {
        return $this->pending() || AiImage::whereIn('status', [AiImage::QUEUED, AiImage::RUNNING])
            ->whereHas('message', fn ($q) => $q->where('conversation_id', $this->conversationId))->exists();
    }

    public function ask(): void
    {
        $this->validate(['question' => ['required', 'string', 'min:3', 'max:4000']], [
            'question.required' => 'Tulis pertanyaannya dulu.',
            'question.min' => 'Pertanyaannya terlalu pendek.',
        ]);

        if ($this->pending()) {
            return;
        }

        $conversation = $this->conversation();
        $conversation->messages()->create(['role' => 'user', 'content' => trim($this->question)]);
        $answer = $conversation->messages()->create(['role' => 'assistant', 'status' => AiMessage::PENDING, 'provider' => app(AdminAssistant::class)->provider($this->provider)]);
        $conversation->update(['title' => $conversation->title ?? Str::limit(trim($this->question), 80)]);

        AnswerAdminQuestion::dispatch($answer->id);
        $this->question = '';
    }

    public function suggest(int $index): void
    {
        $this->question = $this->suggestions()[$index] ?? '';
        $this->ask();
    }

    public function newConversation(): void
    {
        $this->resetRoomForms();

        if ($this->conversation()->messages()->doesntExist()) {
            return;
        }

        // An untouched empty chat is reused, so repeated clicks do not pile up blanks.
        $this->conversationId = (AiConversation::where('user_id', auth()->id())->whereNull('title')->whereDoesntHave('messages')->first()
            ?? AiConversation::create(['user_id' => auth()->id()]))->id;
    }

    /**
     * This admin's chats with at least one question, plus the open one, most
     * recently used first.
     *
     * @return Collection<int, AiConversation>
     */
    public function rooms(): Collection
    {
        return AiConversation::where('user_id', auth()->id())
            ->where(fn ($q) => $q->whereHas('messages')->orWhere('id', $this->conversationId))
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
    }

    public function open(int $id): void
    {
        $this->conversationId = $this->owned($id)->id;
        $this->resetRoomForms();
    }

    public function startRename(int $id): void
    {
        $room = $this->owned($id);
        $this->deletingId = null;
        $this->renamingId = $room->id;
        $this->renameTitle = (string) $room->title;
    }

    public function saveRename(): void
    {
        if ($this->renamingId === null) {
            return;
        }

        $this->validate(['renameTitle' => ['required', 'string', 'max:80']], [
            'renameTitle.required' => 'Nama chat tidak boleh kosong.',
            'renameTitle.max' => 'Nama chat maksimal 80 karakter.',
        ]);

        // Renaming is not using the chat, so it keeps its place in the list.
        $room = $this->owned($this->renamingId);
        $room->timestamps = false;
        $room->update(['title' => preg_replace('/\s+/u', ' ', trim($this->renameTitle))]);
        $this->resetRoomForms();
    }

    public function cancelRename(): void
    {
        $this->resetRoomForms();
    }

    public function askDelete(int $id): void
    {
        $this->renamingId = null;
        $this->deletingId = $this->owned($id)->id;
    }

    public function delete(int $id): void
    {
        $room = $this->owned($id);
        $room->delete();
        $this->resetRoomForms();

        if ($room->id === $this->conversationId) {
            $this->conversationId = AdminAssistant::conversationFor(auth()->id())->id;
        }
    }

    private function owned(int $id): AiConversation
    {
        return AiConversation::where('user_id', auth()->id())->findOrFail($id);
    }

    private function resetRoomForms(): void
    {
        $this->renamingId = null;
        $this->renameTitle = '';
        $this->deletingId = null;
        $this->resetValidation('renameTitle');
    }

    /** A failed answer is removed with its question, so it can be asked again. */
    public function retry(int $id): void
    {
        $failed = $this->conversation()->messages()->whereKey($id)->where('status', AiMessage::FAILED)->first();

        if ($failed) {
            $question = $this->conversation()->messages()->where('id', '<', $failed->id)->where('role', 'user')->latest('id')->first();
            $this->question = (string) $question?->content;
            $question?->delete();
            $failed->delete();
        }
    }

    public function enabled(): bool
    {
        return app(AdminAssistant::class)->enabled();
    }

    public function pending(): bool
    {
        return $this->conversation()->messages()->where('status', AiMessage::PENDING)->exists();
    }

    /** @return Collection<int, AiMessage> */
    public function messages(): Collection
    {
        AiImage::expireStale();

        return $this->conversation()->messages()->with('images')->get();
    }

    /** @return list<string> */
    public function suggestions(): array
    {
        return [
            'Bagaimana penjualan dan biaya iklan 7 hari terakhir dibanding 7 hari sebelumnya?',
            'Siapa saja yang pesan tapi belum bayar minggu ini?',
            'Pertanyaan diskusi mana yang belum dijawab? Buatkan draf balasannya.',
            'Siswa kelas AC mana yang belum mulai menonton?',
            'Buat motion Reels promosi kelas online AC dengan harga dari data, ajakan Daftar sekarang.',
            'Buat poster feed promosi kelas online AC dengan harga dari data, foto mekanik memeriksa AC mobil.',
        ];
    }

    public static function html(?string $text): string
    {
        return Str::markdown((string) $text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }

    private function conversation(): AiConversation
    {
        return AiConversation::where('user_id', auth()->id())->findOrFail($this->conversationId);
    }
}
