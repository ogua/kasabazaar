<?php

namespace App\Filament\Resources\ItemTypeResource\Pages;

use App\Filament\Actions\AuditHistoryAction;
use App\Filament\Resources\ItemTypeResource;
use Filament\Resources\Pages\EditRecord;

class EditItemType extends EditRecord
{
    protected static string $resource = ItemTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [AuditHistoryAction::make()];
    }
}
