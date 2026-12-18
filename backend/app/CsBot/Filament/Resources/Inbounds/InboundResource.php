<?php

namespace App\CsBot\Filament\Resources\Inbounds;

use App\CsBot\Filament\Resources\Inbounds\Pages\ListInbounds;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Every comment and DM the bot has seen, with what it decided and why. This
 * is where drafts are checked before a branch goes live, and where the
 * branch's CS finds what was handed to them.
 */
class InboundResource extends Resource
{
    protected static ?string $model = Inbound::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'CS Bot Pitcar';

    protected static ?string $navigationLabel = 'Pesan masuk';

    protected static ?string $modelLabel = 'pesan masuk';

    protected static ?string $pluralModelLabel = 'Pesan masuk';

    protected static ?string $slug = 'cs-bot/pesan-masuk';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['branch', 'latestReply', 'handoff']);
    }

    public static function getNavigationBadge(): ?string
    {
        $open = Inbound::where('status', Inbound::HANDED_OFF)->whereHas('handoff', fn ($q) => $q->whereNull('resolved_at'))->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function color(string $status): string
    {
        return match ($status) {
            Inbound::REPLIED => 'success',
            Inbound::DRAFTED => 'info',
            Inbound::HANDED_OFF, Inbound::FAILED => 'danger',
            Inbound::PENDING => 'warning',
            default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Belum ada pesan masuk')
            ->emptyStateDescription('Pesan muncul setelah bot dinyalakan, kunci Tebar diisi, dan ada cabang yang aktif.')
            ->columns([
                TextColumn::make('received_at')
                    ->label('Masuk')
                    ->since()
                    ->dateTimeTooltip('d M Y H:i')
                    ->sortable(),

                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->description(fn (Inbound $record) => ($record->isComment() ? 'Komentar' : 'DM').' · '.($record->platform ?: '-').' @'.$record->account_username),

                TextColumn::make('text')
                    ->label('Pelanggan menulis')
                    ->description(fn (Inbound $record) => '@'.($record->author_username ?: 'tanpa nama'), position: 'above')
                    ->wrap()
                    ->limit(240)
                    ->searchable(['text', 'author_username']),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => Inbound::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::color($state))
                    ->description(fn (Inbound $record) => match (true) {
                        $record->handoff !== null => $record->handoff->reasonLabel().($record->handoff->resolved_at ? ' · selesai' : ''),
                        default => $record->skip_reason ? str_replace('_', ' ', $record->skip_reason) : null,
                    }),

                TextColumn::make('latestReply.text')
                    ->label('Keputusan bot')
                    ->state(fn (Inbound $record) => $record->latestReply?->text ?: ($record->latestReply ? Reply::ACTION_LABELS[$record->latestReply->action] ?? '-' : '-'))
                    ->description(function (Inbound $record) {
                        $reply = $record->latestReply;

                        if ($reply === null) {
                            return null;
                        }

                        return collect([
                            $reply->sent_at ? 'Terkirim' : ($reply->error ? 'Gagal kirim: '.$reply->error : ($reply->mode === 'draft' ? 'Draf, tidak dikirim' : null)),
                            $reply->category,
                            $reply->confidence !== null ? 'yakin '.number_format($reply->confidence, 2) : null,
                            $reply->reason,
                        ])->filter()->implode(' · ');
                    })
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('branch_id')->label('Cabang')->relationship('branch', 'name'),
                SelectFilter::make('status')->label('Status')->options(Inbound::STATUS_LABELS),
                SelectFilter::make('kind')->label('Jenis')->options([Inbound::COMMENT => 'Komentar', Inbound::DM => 'DM']),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Buka postingan')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (Inbound $record) => $record->context['post_permalink'] ?? null, shouldOpenInNewTab: true)
                    ->visible(fn (Inbound $record) => filled($record->context['post_permalink'] ?? null)),

                Action::make('resolve')
                    ->label('Tandai selesai')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Tandai bahwa CS sudah menangani pesan ini. Untuk DM, bot boleh membalas percakapan ini lagi setelahnya.')
                    ->visible(fn (Inbound $record) => $record->handoff !== null && $record->handoff->resolved_at === null)
                    ->action(fn (Inbound $record) => $record->handoff->update(['resolved_at' => now(), 'resolved_by' => auth()->id()])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListInbounds::route('/')];
    }
}
