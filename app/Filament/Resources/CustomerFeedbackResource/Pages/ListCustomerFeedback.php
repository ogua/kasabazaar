<?php

namespace App\Filament\Resources\CustomerFeedbackResource\Pages;

use App\Filament\Actions\SpamActions;
use App\Filament\Resources\CustomerFeedbackResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;

class ListCustomerFeedback extends ListRecords
{
    protected static string $resource = CustomerFeedbackResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return SpamActions::tabs(static::getModel(), 'Feedback & complaints');
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
