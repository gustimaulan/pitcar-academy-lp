<?php

namespace App\Filament\Resources\WaConversations\Pages;

use App\Filament\Resources\WaConversations\WaConversationResource;
use App\Services\WhatsAppAi\Handoff;
use App\Services\WhatsAppAi\Settings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewWaConversation extends ViewRecord
{
    protected static string $resource = WaConversationResource::class;

    public function getTitle(): string
    {
        return 'WhatsApp: '.$this->record->displayName();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('release')
                ->label('Kembalikan ke AI')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('success')
                ->visible(fn () => $this->record->isHandedOff() || $this->record->humanRepliedWithin(Settings::humanSilenceHours()))
                ->requiresConfirmation()
                ->modalHeading('Kembalikan percakapan ini ke AI?')
                ->modalDescription('AI mulai menjawab lagi dari pesan pelanggan berikutnya, dan label di kirimdev dilepas. Pesan yang sudah masuk tidak dijawab ulang.')
                ->action(function (Handoff $handoff) {
                    $handoff->release($this->record, auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('Dikembalikan ke AI')->send();
                }),
            Action::make('pause')
                ->label('Jeda AI')
                ->icon('heroicon-o-pause')
                ->color('gray')
                ->visible(fn () => ! $this->record->isPaused() && ! $this->record->isHandedOff())
                ->requiresConfirmation()
                ->modalHeading('Jeda AI di percakapan ini?')
                ->modalDescription('AI tidak membalas sampai kamu mengaktifkannya lagi. Tidak ada pesan ke pelanggan.')
                ->action(function (Handoff $handoff) {
                    $handoff->pause($this->record, auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('AI dijeda untuk percakapan ini')->send();
                }),
            Action::make('resume')
                ->label('Aktifkan AI lagi')
                ->icon('heroicon-o-play')
                ->color('success')
                ->visible(fn () => $this->record->isPaused() && ! $this->record->isHandedOff())
                ->action(function (Handoff $handoff) {
                    $handoff->resume($this->record);
                    $this->record->refresh();
                    Notification::make()->success()->title('AI aktif lagi')->send();
                }),
            Action::make('whatsapp')
                ->label('Buka di WhatsApp')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->url(fn () => 'https://wa.me/'.$this->record->phone)
                ->openUrlInNewTab(),
        ];
    }
}
