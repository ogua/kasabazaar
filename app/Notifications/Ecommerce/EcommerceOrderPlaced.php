<?php

namespace App\Notifications\Ecommerce;

use App\Models\EcommerceOrder;
use App\Notifications\Concerns\RoutesTextToWhatsapp;
use App\Notifications\Messages\WhatsappTemplateMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EcommerceOrderPlaced extends Notification implements ShouldQueue
{
    use Queueable, RoutesTextToWhatsapp;

    public function __construct(public readonly EcommerceOrder $order) {}

    public function via(object $notifiable): array
    {
        // Nobody has proved a guest's phone number is theirs, so an unpaid guest order is
        // announced by email only. Texts start once it is paid.
        return $notifiable->is_guest ? ['mail'] : ['database', 'mail', $this->textChannel($notifiable)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($notifiable->is_guest) {
            $hours = (int) config('ecommerce.guest_order_payment_hours');

            return (new MailMessage)
                ->subject("Complete your order — {$this->order->order_number}")
                ->greeting("Hi {$notifiable->name},")
                ->line("Order {$this->order->order_number} is reserved for you. Total: GHS {$this->order->total_ghs}.")
                ->line("If you have not paid yet, please pay within {$hours} hours. After that the order is cancelled and the items go back on sale.")
                ->action('View or pay for your order', $this->order->customerUrl())
                ->line('This link is private to you. Keep this email: it is how you follow your order, pay any delivery cost and ask for a return.')
                ->line('If you did not place this order, you can ignore this email.');
        }

        return (new MailMessage)
            ->subject("Order Placed — {$this->order->order_number}")
            ->greeting("Hi {$notifiable->name},")
            ->line("Thanks for your order! Order {$this->order->order_number} has been placed and is awaiting review.")
            ->line("Total: GHS {$this->order->total_ghs}")
            ->action('Track Your Order', $this->trackingUrl())
            ->line('We will let you know as soon as your order is approved.');
    }

    public function toSms(object $notifiable): string
    {
        return "Your order {$this->order->order_number} has been placed. Total GHS {$this->order->total_ghs}. Track: {$this->trackingUrl()}";
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Order Placed',
            'body' => "Your order {$this->order->order_number} has been placed and is awaiting staff review.",
            'type' => 'ecommerce_order',
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'total_ghs' => $this->order->total_ghs,
        ];
    }

    private function trackingUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/track-order/'.rawurlencode($this->order->order_number);
    }

    public function toWhatsapp(object $notifiable): ?WhatsappTemplateMessage
    {
        return $this->orderStatusMessage($notifiable, 'placed');
    }
}
