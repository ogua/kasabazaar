<?php

namespace App\Observers;

use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\PaymentReceived;
use App\Services\Billing\LateFeeService;
use App\Services\PushNotificationService;
use App\Services\ShipmentNotifier;

class PaymentObserver
{
    public function created(Payment $payment): void
    {
        if (! $payment->shipment_id) {
            return;
        }

        $shipment = $payment->shipment;
        if (! $shipment) {
            return;
        }

        // Before the receipt goes out, so it quotes the right balance.
        $this->syncShipment($shipment->id);
        $shipment->refresh();

        $clientUser = User::where('client_id', $shipment->client_id)
            ->whereNotNull('client_id')
            ->first();

        if ($clientUser) {
            // Database notification
            $clientUser->notify(new PaymentReceived($payment));

            // Push notification
            app(PushNotificationService::class)->sendToUser(
                $clientUser->id,
                'Payment Received',
                "Your payment of USD {$payment->amount_usd} has been recorded.",
                ['type' => 'payment_received', 'payment_id' => $payment->id, 'shipment_id' => $shipment->id]
            );
        }

        // Email + SMS confirmation to the sender with tracking + payment links
        ShipmentNotifier::sent($shipment, 'payment_received', ['payment' => $payment]);
    }

    public function updated(Payment $payment): void
    {
        foreach (array_unique(array_filter([$payment->shipment_id, $payment->getOriginal('shipment_id')])) as $shipmentId) {
            $this->syncShipment($shipmentId);
        }
    }

    public function deleted(Payment $payment): void
    {
        if ($payment->shipment_id) {
            $this->syncShipment($payment->shipment_id);
        }
    }

    /**
     * Keep the shipment's paid figure right, and take back a late fee when the payment turns
     * out to have been made in time.
     */
    private function syncShipment(string $shipmentId): void
    {
        $shipment = Shipment::find($shipmentId);

        if ($shipment) {
            app(LateFeeService::class)->reassess($shipment);
            $shipment->recalculatePaymentStatus();
        }
    }
}
