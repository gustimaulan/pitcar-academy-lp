<?php

namespace App\Filament\Resources\WaConversations;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\WaConversations\Pages\ListWaConversations;
use App\Filament\Resources\WaConversations\Pages\ViewWaConversation;
use App\Filament\Resources\WaConversations\Tables\WaConversationsTable;
use App\Models\WaConversation;
use App\Services\WhatsAppAi\Handoff;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Chats on the academy WhatsApp number answered by the AI: who wrote, what the
 * AI said, and which ones were handed to the team. Read-only except for the
 * release and pause actions on a chat's page.
 */
class WaConversationResource extends Resource
{
    protected static ?string $model = WaConversation::class;

    protected static ?string $slug = 'whatsapp-ai';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Kelas online';

    protected static ?string $navigationLabel = 'WhatsApp AI';

    protected static ?string $modelLabel = 'Percakapan WhatsApp';

    protected static ?string $pluralModelLabel = 'WhatsApp AI';

    protected static ?int $navigationSort = 6;

    // Buyers' phone numbers and messages: same people who see the class orders.
    public static function canViewAny(): bool
    {
        return auth()->user()?->seesAllLeads() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** Chats waiting for a person. */
    public static function getNavigationBadge(): ?string
    {
        $count = WaConversation::whereNotNull('handed_off_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Diserahkan ke CS';
    }

    public static function table(Table $table): Table
    {
        return WaConversationsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Pelanggan')
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    TextEntry::make('displayName')->label('Nama')->state(fn (WaConversation $r) => $r->displayName())->inlineLabel(),
                    TextEntry::make('phone')->label('Nomor')->state(fn (WaConversation $r) => '+'.$r->phone)->copyable()->inlineLabel(),
                    TextEntry::make('status')->label('Status')->state(fn (WaConversation $r) => $r->statusLabel())->badge()
                        ->color(fn (WaConversation $r) => WaConversationsTable::color($r->status()))->inlineLabel(),
                    TextEntry::make('handoff')->label('Alasan diserahkan')->inlineLabel()
                        ->visible(fn (WaConversation $r) => $r->isHandedOff())
                        ->state(fn (WaConversation $r) => (Handoff::REASON_LABELS[$r->handoff_reason] ?? $r->handoff_reason).' ('.$r->handed_off_at->timezone(config('app.display_timezone'))->format('d M H:i').')'),
                    TextEntry::make('handoff_summary')->label('Ringkasan dari AI')->inlineLabel()->columnSpanFull()
                        ->visible(fn (WaConversation $r) => filled($r->handoff_summary)),
                    TextEntry::make('label')->label('Label kirimdev')->inlineLabel()
                        ->visible(fn (WaConversation $r) => $r->isHandedOff())
                        ->state(fn (WaConversation $r) => $r->handoff_label_at ? 'Terpasang' : 'Belum terpasang, pasang manual di kirimdev')
                        ->color(fn (WaConversation $r) => $r->handoff_label_at ? 'success' : 'warning'),
                    TextEntry::make('lead')->label('Lead')->inlineLabel()
                        ->visible(fn (WaConversation $r) => $r->lead_id !== null)
                        ->state(fn (WaConversation $r) => $r->lead?->name.' ('.$r->lead?->lead_code.')')
                        ->url(fn (WaConversation $r) => LeadResource::getUrl('view', ['record' => $r->lead_id])),
                ]),
            Section::make('Percakapan')
                ->columnSpanFull()
                ->schema([View::make('filament.wa-thread')]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWaConversations::route('/'),
            'view' => ViewWaConversation::route('/{record}'),
        ];
    }
}
