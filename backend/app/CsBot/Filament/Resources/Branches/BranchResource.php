<?php

namespace App\CsBot\Filament\Resources\Branches;

use App\CsBot\Filament\Resources\Branches\Pages\CreateBranch;
use App\CsBot\Filament\Resources\Branches\Pages\EditBranch;
use App\CsBot\Filament\Resources\Branches\Pages\ListBranches;
use App\CsBot\Models\Branch;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The branches the CS bot answers for. A branch is one Tebar workspace; a new
 * branch is a new row here, no code change. What the bot may say about a
 * branch is its Knowledge, so only an admin edits it.
 */
class BranchResource extends Resource
{
    protected static ?string $model = Branch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'CS Bot Pitcar';

    protected static ?string $navigationLabel = 'Cabang';

    protected static ?string $modelLabel = 'cabang';

    protected static ?string $pluralModelLabel = 'Cabang';

    protected static ?string $slug = 'cs-bot/cabang';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cabang')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama cabang')
                        ->required()
                        ->maxLength(100)
                        ->placeholder('Pitcar Purbalingga')
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn ($state, $set, $get) => blank($get('slug')) ? $set('slug', Str::slug((string) $state)) : null),

                    TextInput::make('slug')
                        ->label('Kode cabang')
                        ->required()
                        ->maxLength(100)
                        ->regex('/^[a-z0-9-]+$/')
                        ->validationMessages(['regex' => 'Pakai huruf kecil, angka, dan strip saja.'])
                        ->unique(ignoreRecord: true),

                    TextInput::make('tebar_profile_id')
                        ->label('Workspace Tebar (ID atau External ID)')
                        ->maxLength(64)
                        ->unique(ignoreRecord: true)
                        ->helperText('ID workspace cabang ini di Tebar, atau External ID yang kamu isi di Tebar > Workspace > Ubah workspace (misalnya "purwokerto"). Tanpa ini bot tidak tahu komentar dan DM mana milik cabang ini.'),

                    TextInput::make('cs_whatsapp')
                        ->label('Nomor WA CS cabang')
                        ->maxLength(30)
                        ->placeholder('6281234567890')
                        ->helperText('Boleh disebut bot ke pelanggan. Notifikasi operan ke nomor ini belum aktif.'),
                ]),

            Section::make('Saklar')
                ->columns(2)
                ->schema([
                    Toggle::make('is_active')
                        ->label('Bot memproses cabang ini')
                        ->helperText('Mati: komentar dan DM cabang ini tidak diambil sama sekali.'),

                    Select::make('mode')
                        ->label('Mode')
                        ->options([Branch::DRAFT => 'Draf: bot menulis balasan, tidak mengirim', Branch::LIVE => 'Live: bot mengirim balasan'])
                        ->default(Branch::DRAFT)
                        ->required()
                        ->selectablePlaceholder(false)
                        ->helperText('Mulai dari Draf. Naikkan ke Live setelah drafnya diperiksa beberapa hari, dan setelah "Balas dengan AI" di Tebar untuk cabang ini dimatikan.'),
                ]),

            Section::make('Knowledge')
                ->description('Satu-satunya sumber fakta bot tentang cabang ini. Yang tidak tertulis di sini tidak akan dijawab, tetapi dioper ke CS. Tautan, nomor telepon, dan harga yang tidak tertulis di sini ditahan sebelum terkirim.')
                ->schema([
                    Textarea::make('knowledge')
                        ->label('Alamat, jam buka, layanan, promo dan masa berlakunya')
                        ->rows(16)
                        ->maxLength(20000)
                        ->placeholder("Alamat: ...\nJam buka: Senin sampai Sabtu, 08.00 sampai 17.00 WIB\nLayanan: ...\nPromo: ... (berlaku sampai ...)"),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->emptyStateHeading('Belum ada cabang')
            ->emptyStateDescription('Tambahkan cabang dan ID workspace Tebar-nya supaya bot mulai mengambil komentar dan DM.')
            ->columns([
                TextColumn::make('name')->label('Cabang')->searchable()->sortable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                TextColumn::make('mode')
                    ->label('Mode')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === Branch::LIVE ? 'Live' : 'Draf')
                    ->color(fn (string $state) => $state === Branch::LIVE ? 'success' : 'gray'),
                IconColumn::make('knowledge')
                    ->label('Knowledge')
                    ->state(fn (Branch $record) => filled($record->knowledge))
                    ->boolean(),
                TextColumn::make('inbound_count')->label('Pesan masuk')->counts('inbound')->sortable(),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBranches::route('/'),
            'create' => CreateBranch::route('/create'),
            'edit' => EditBranch::route('/{record}/edit'),
        ];
    }
}
