<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Models\WaMessage;
use App\Services\Ai\Claude;
use App\Services\Kirimdev\KirimdevClient;
use App\Services\WhatsAppAi\Settings;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Switch and limits of the WhatsApp AI. Saved in app_settings, so changing
 * them needs no deploy; the secrets stay in .env.
 */
class WhatsAppAiSettings extends Page
{
    protected static ?string $title = 'WhatsApp AI';

    protected static ?string $slug = 'pengaturan/whatsapp-ai';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    public ?array $data = [];

    // It decides what the business says to customers and what it costs: admins only.
    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'enabled' => Settings::enabled(),
            'handoff_label' => Settings::handoffLabel(),
            'handoff_message' => trim((string) AppSetting::get('wa_ai.handoff_message')) ?: Settings::DEFAULT_HANDOFF_MESSAGE,
            'business_hours_note' => Settings::businessHoursNote(),
            'payment_note' => Settings::paymentNote(),
            'debounce_seconds' => Settings::debounceSeconds(),
            'human_silence_hours' => Settings::humanSilenceHours(),
            'max_replies_per_day' => Settings::maxRepliesPerDay(),
            'max_replies_per_number_per_hour' => Settings::maxRepliesPerNumberPerHour(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Saklar')
                    ->description($this->status())
                    ->schema([
                        Toggle::make('enabled')
                            ->label('AI membalas WhatsApp otomatis')
                            ->helperText('Kalau mati, pesan tetap dicatat di daftar percakapan tapi tidak dibalas. Mematikannya tidak menghapus apa pun.'),
                    ]),
                Section::make('Saat diserahkan ke tim')
                    ->schema([
                        TextInput::make('handoff_label')
                            ->label('Nama label di kirimdev')
                            ->helperText('Kontak diberi label ini supaya tim melihatnya di inbox kirimdev. Dibuat otomatis kalau belum ada.')
                            ->required()
                            ->maxLength(50),
                        Textarea::make('handoff_message')
                            ->label('Pesan ke pelanggan')
                            ->helperText('Dikirim satu kali saat percakapan diserahkan. AI diam setelahnya sampai kamu mengembalikannya.')
                            ->required()
                            ->rows(3)
                            ->maxLength(600),
                        Textarea::make('business_hours_note')
                            ->label('Catatan jam kerja (opsional)')
                            ->helperText('Ditambahkan di akhir pesan di atas dan diberitahukan ke AI. Contoh: Tim kami membalas Senin sampai Sabtu pukul 08.00 sampai 17.00 WIB.')
                            ->rows(2)
                            ->maxLength(300),
                    ]),
                Section::make('Cara bayar yang boleh disebut AI')
                    ->schema([
                        Textarea::make('payment_note')
                            ->label('Teks metode pembayaran (opsional)')
                            ->helperText('Kosong: AI hanya bilang pilihan bayar muncul di halaman pembayaran, tanpa menyebut metode tertentu. Isi hanya metode yang benar-benar aktif di DOKU, misalnya: Pembayaran lewat Virtual Account bank dan QRIS.')
                            ->rows(3)
                            ->maxLength(500),
                    ]),
                Section::make('Batas dan waktu')
                    ->description('0 berarti tanpa batas. Saat batas tercapai, percakapan baru diserahkan ke tim, bukan dibiarkan tanpa jawaban.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('max_replies_per_day')->label('Maks. balasan AI per hari')->numeric()->minValue(0)->maxValue(100000)->required(),
                        TextInput::make('max_replies_per_number_per_hour')->label('Maks. balasan AI per nomor per jam')->numeric()->minValue(0)->maxValue(1000)->required(),
                        TextInput::make('debounce_seconds')->label('Tunggu sebelum menjawab (detik)')->helperText('Pesan beruntun dalam waktu ini dijawab sekaligus.')->numeric()->minValue(0)->maxValue(300)->required(),
                        TextInput::make('human_silence_hours')->label('AI diam setelah tim membalas (jam)')->helperText('Berlaku kalau tim membalas dari inbox kirimdev atau HP.')->numeric()->minValue(0)->maxValue(168)->required(),
                    ]),
                Section::make('Pasang di kirimdev')
                    ->collapsed()
                    ->schema([
                        Text::make('1. Di dashboard kirimdev, buat webhook subscription ke: '.url('/api/webhooks/kirimdev')),
                        Text::make('2. Pilih event message.received, message.sent, dan message.status.'),
                        Text::make('3. Salin initial_secret yang ditampilkan sekali, isi sebagai KIRIMDEV_WEBHOOK_SECRET di .env server, lalu jalankan php artisan config:cache.'),
                        Text::make('4. Pastikan worker antrean berjalan (php artisan queue:work), karena balasan dikirim dari antrean.'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Simpan')->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        Settings::put('enabled', (bool) $data['enabled']);
        Settings::put('handoff_label', trim((string) $data['handoff_label']));
        Settings::put('handoff_message', trim((string) $data['handoff_message']));
        Settings::put('business_hours_note', trim((string) ($data['business_hours_note'] ?? '')));
        Settings::put('payment_note', trim((string) ($data['payment_note'] ?? '')));

        foreach (['debounce_seconds', 'human_silence_hours', 'max_replies_per_day', 'max_replies_per_number_per_hour'] as $key) {
            Settings::put($key, max(0, (int) $data[$key]));
        }

        Notification::make()->success()->title('Pengaturan WhatsApp AI tersimpan')->send();
    }

    /** What is missing before the AI can work, or how much it has done today. */
    private function status(): string
    {
        $missing = array_keys(array_filter([
            'KIRIMDEV_API_KEY dan KIRIMDEV_PHONE_NUMBER_ID' => ! app(KirimdevClient::class)->configured(),
            'KIRIMDEV_WEBHOOK_SECRET' => blank(config('kirimdev.webhook_secret')),
            'ANTHROPIC_API_KEY' => ! app(Claude::class)->configured(),
        ]));

        if ($missing !== []) {
            return 'Belum lengkap, isi di .env server: '.implode(', ', $missing).'.';
        }

        $start = CarbonImmutable::now(config('app.display_timezone'))->startOfDay()->utc();
        $today = WaMessage::where('direction', WaMessage::OUT)
            ->where(fn ($q) => $q->where('input_tokens', '>', 0)->orWhere('cache_read_tokens', '>', 0)->orWhere('cache_write_tokens', '>', 0))
            ->where('created_at', '>=', $start)->count();

        return (Settings::enabled() ? 'Aktif.' : 'Mati.').' Balasan AI hari ini: '.$today.'.';
    }
}
