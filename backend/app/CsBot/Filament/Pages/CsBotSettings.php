<?php

namespace App\CsBot\Filament\Pages;

use App\CsBot\Brain\Claude;
use App\CsBot\Models\Branch;
use App\CsBot\Settings;
use App\CsBot\Tebar\TebarClient;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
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
 * The master switch and the "Mincar" style of the CS bot. Saved in
 * app_settings, so changing them needs no deploy; the keys stay in .env.
 */
class CsBotSettings extends Page
{
    protected static ?string $title = 'Pengaturan CS Bot';

    protected static ?string $navigationLabel = 'Pengaturan';

    protected static ?string $slug = 'cs-bot/pengaturan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'CS Bot Pitcar';

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    // It decides what Pitcar says in public: admins only.
    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['enabled' => Settings::enabled(), 'style' => Settings::style()]);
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
                            ->label('CS Bot berjalan')
                            ->helperText('Mati: tidak ada komentar atau DM yang diambil dari Tebar. Yang sudah tercatat tidak dihapus. Tiap cabang masih punya saklar dan mode sendiri di menu Cabang.'),
                    ]),
                Section::make('Gaya "Mincar"')
                    ->description('Sama untuk semua cabang. Fakta tentang cabang (alamat, jam buka, promo) diisi di Knowledge tiap cabang, bukan di sini.')
                    ->schema([
                        Textarea::make('style')
                            ->label('Instruksi gaya dan aturan')
                            ->required()
                            ->rows(18)
                            ->maxLength(6000),
                    ]),
                Section::make('Sebelum cabang dinaikkan ke Live')
                    ->collapsed()
                    ->schema([
                        Text::make('1. Isi Knowledge cabang, lalu periksa draf bot di menu Pesan masuk selama beberapa hari.'),
                        Text::make('2. Matikan "Balas dengan AI" di automation Tebar cabang itu, supaya pelanggan tidak dibalas dua kali.'),
                        Text::make('3. Pastikan worker antrean berjalan (php artisan queue:work), karena balasan dikirim dari antrean.'),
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
        Settings::put('style', trim((string) $data['style']) === trim(Settings::DEFAULT_STYLE) ? null : trim((string) $data['style']));

        Notification::make()->title('Pengaturan CS Bot disimpan')->success()->send();
    }

    private function status(): string
    {
        $missing = array_keys(array_filter([
            'CSBOT_TEBAR_API_KEY' => ! app(TebarClient::class)->configured(),
            'CSBOT_ANTHROPIC_API_KEY' => ! app(Claude::class)->configured(),
        ]));

        $active = Branch::where('is_active', true)->count();
        $live = Branch::where('is_active', true)->where('mode', Branch::LIVE)->count();

        return ($missing === [] ? 'Kunci Tebar dan Anthropic sudah terisi.' : 'Belum diisi: '.implode(', ', $missing).' (kunci Anthropic juga bisa diisi dari Sokasistem).')
            .' Cabang aktif: '.$active.' ('.$live.' live, '.($active - $live).' draf).';
    }
}
