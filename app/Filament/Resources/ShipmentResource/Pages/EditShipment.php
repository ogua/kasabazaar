<?php

namespace App\Filament\Resources\ShipmentResource\Pages;

use App\Filament\Actions\AuditHistoryAction;
use App\Filament\Resources\ShipmentResource;
use App\Services\Billing\LateFeeService;
use App\Services\Billing\ShipmentTaxService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditShipment extends EditRecord
{
    use EditRecord\Concerns\HasWizard;

    protected static string $resource = ShipmentResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Parse and sync shipping_reference fields if reference was edited
        if (! empty($data['shipping_reference'])) {
            $parsed = \App\Models\Shipment::parseShippingReference($data['shipping_reference']);
            if ($parsed) {
                $data['container_number'] = $parsed['container_number'];
                $data['client_sequence'] = $parsed['container_seq_year'];
                $data['total_shipment_sequence'] = $parsed['client_seq'];
            }
        }

        unset($data['single_receiver_name']);
        unset($data['single_receiver_phone']);
        unset($data['single_receiver_email']);
        unset($data['single_receiver_id_type']);
        unset($data['single_receiver_id_number']);
        unset($data['single_receiver_country']);
        unset($data['single_receiver_state']);
        unset($data['single_receiver_city']);
        unset($data['single_receiver_address']);
        unset($data['receiver_mode']);

        return CreateShipment::withTaxDefaults($data);
    }

    protected function hasSkippableSteps(): bool
    {
        return true;
    }

    protected function getSteps(): array
    {
        return CreateShipment::formSteps();
    }

    protected function getHeaderActions(): array
    {
        return [
            AuditHistoryAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function afterSave(): void
    {
        // Fresh, because the items and payments saved with the form may have moved the total.
        $shipment = $this->getRecord()->refresh();

        app(ShipmentTaxService::class)->apply($shipment);
        app(LateFeeService::class)->reassess($shipment);

        $shipment->recalculatePaymentStatus();
    }

    // Add any additional methods if needed
    protected function getSavedNotification(): ?Notification
    {
        $shipment = $this->getRecord();

        return // Show success notification with invoice options
            Notification::make()
                ->title('Shipment Created!')
                ->body("Tracking: {$shipment->tracking_number}")
                ->success()
                ->actions([
                    // \Filament\Notifications\Actions\Action::make('view_invoice')
                    //     ->label('View Invoice')
                    //     ->url(route('shipping-invoice', $shipment->id))
                    //     ->openUrlInNewTab(),
                    \Filament\Notifications\Actions\Action::make('download_pdf')
                        ->label('View Invoice')
                        ->url(route('shipping-invoice-pdf', $shipment->id))
                        ->openUrlInNewTab(),
                    \Filament\Notifications\Actions\Action::make('print_label')
                        ->label('Print Shipping Label')
                        ->url(route('shipping-label', $shipment->id))
                        ->openUrlInNewTab()
                        ->color('warning'),
                ])
                ->persistent()
                ->send();
    }
}
