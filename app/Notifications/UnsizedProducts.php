<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The weekly staff email on products that still need an item type or size.
 */
class UnsizedProducts extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $examples
     */
    public function __construct(public int $count, public array $examples) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("{$this->count} product(s) need an item type")
            ->greeting('Products to look at')
            ->line("{$this->count} product(s) have no item type or size, so their import tax is only worked out when someone types in the goods value.")
            ->line('Newest: '.implode(', ', $this->examples).'.');

        return $mail
            ->action('Open the admin', url('/admin'))
            ->line('In Products, use the "Needs size review" filter, tick the ones that are the same kind of thing and choose "Set item type".');
    }
}
