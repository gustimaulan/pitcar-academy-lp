<?php

namespace App\Filament\Resources\WaConversations\Tables;

use App\Filament\Resources\WaConversations\WaConversationResource;
use App\Models\WaConversation;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WaConversationsTable
{
    public static function color(string $status): string
    {
        return match ($status) {
            WaConversation::STATUS_AI => 'success',
            WaConversation::STATUS_HANDED_OFF => 'danger',
            WaConversation::STATUS_PAUSED => 'gray',
            default => 'warning',
        };
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('last_message_at', 'desc')
            ->recordUrl(fn (WaConversation $record) => WaConversationResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Belum ada percakapan di sini')
            ->emptyStateDescription('Percakapan muncul setelah webhook kirimdev mulai menerima pesan.')
            ->columns([
                TextColumn::make('name')
                    ->label('Pelanggan')
                    ->state(fn (WaConversation $record) => $record->displayName())
                    ->description(fn (WaConversation $record) => $record->name ? '+'.$record->phone : null)
                    ->searchable(['name', 'phone']),

                TextColumn::make('last_message_preview')
                    ->label('Pesan terakhir')
                    ->wrap()
                    ->limit(100),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (WaConversation $record) => $record->statusLabel())
                    ->color(fn (WaConversation $record) => self::color($record->status())),

                TextColumn::make('last_message_at')
                    ->label('Terakhir')
                    ->since()
                    ->dateTimeTooltip('d M Y H:i')
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make()->label('Buka'),
            ]);
    }
}
