<?php

namespace App\Notifications\Ecommerce;

use App\Enums\EcommerceOrderPaymentStatus;
use App\Models\EcommerceOrder;
use App\Notifications\Concerns\RoutesTextToWhatsapp;
use App\Notifications\Messages\WhatsappTemplateMessage;
use App\Services\Whatsapp\WhatsappSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VendorNewOrderReceived extends Notification implements ShouldQueue
{
    use Queueable, RoutesTextToWhatsapp;

    public function __construct(public readonly EcommerceOrder $order) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail', $this->textChannel($notifiable)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("New Order Received — {$this->order->order_number}")
            ->greeting("Hi {$notifiable->name},")
            ->line("You have a new order {$this->order->order_number}. {$this->paymentState()}")
            ->line("Total: GHS {$this->order->total_ghs}")
            ->line('Manage it from your vendor dashboard.');
    }

    public function toSms(object $notifiable): string
    {
        return "New order {$this->order->order_number} received, GHS {$this->order->total_ghs}. {$this->paymentState()}";
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'New Order Received',
            'body' => "You have a new order {$this->order->order_number}. {$this->paymentState()}",
            'type' => 'vendor_order',
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'total_ghs' => $this->order->total_ghs,
        ];
    }

    private function paymentState(): string
    {
        return $this->order->payment_status === EcommerceOrderPaymentStatus::Paid
            ? 'It is paid and ready to process.'
            : 'Awaiting customer payment.';
    }

    public function toWhatsapp(object $notifiable): ?WhatsappTemplateMessage
    {
        return new WhatsappTemplateMessage(
            sender: WhatsappSettings::SENDER_MARKETPLACE,
            event: 'vendor_new_order',
            params: [$notifiable->name ?? 'Vendor', $this->order->order_number, 'GHS '.number_format((float) $this->order->total_ghs, 2)],
            buttonUrlSuffix: $this->order->order_number,
            reference: $this->order->order_number,
        );
    }
}
