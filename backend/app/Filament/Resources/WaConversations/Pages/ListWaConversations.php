<?php

namespace App\Filament\Resources\WaConversations\Pages;

use App\Filament\Resources\WaConversations\WaConversationResource;
use App\Models\WaConversation;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListWaConversations extends ListRecords
{
    protected static string $resource = WaConversationResource::class;

    public function getSubheading(): ?string
    {
        return 'Percakapan di nomor WhatsApp Pitcar Academy. AI menjawab pertanyaan kelas, harga, dan cara bayar; keluhan dan permintaan bicara dengan orang diserahkan ke tim lewat label di kirimdev.';
    }

    public function getTabs(): array
    {
        return [
            'handed_off' => Tab::make('Perlu CS')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('handed_off_at'))
                ->badge(fn () => WaConversation::whereNotNull('handed_off_at')->count() ?: null)
                ->badgeColor('danger'),
            'all' => Tab::make('Semua'),
        ];
    }
}
