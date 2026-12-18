<?php

namespace App\CsBot\Filament\Resources\Branches\Pages;

use App\CsBot\Filament\Resources\Branches\BranchResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBranch extends EditRecord
{
    protected static string $resource = BranchResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->modalDescription('Semua pesan masuk, draf, dan operan cabang ini ikut terhapus.')];
    }
}
