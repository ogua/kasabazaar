<?php

namespace App\Notifications;

use App\Models\Shipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The weekly staff email on overdue shipment balances.
 */
class PaymentDefaultersDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{count: int, total: float, late_fees: float}  $summary
     * @param  list<string>  $newlyOverdue
     * @param  list<string>  $largest
     */
    public function __construct(
        public array $summary,
        public array $newlyOverdue,
        public array $largest,
    ) {}

    /**
     * One line of the email for a shipment.
     */
    public static function line(Shipment $shipment): string
    {
        return "{$shipment->shipping_reference}, ".($shipment->client?->name ?? 'no client').': $'
            .number_format($shipment->balanceFromPaid(), 2).", {$shipment->daysOverdue()} day(s) overdue";
    }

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
            ->subject("Overdue shipments: {$this->summary['count']} owing \$".number_format($this->summary['total'], 2))
            ->greeting('Overdue shipment balances')
            ->line("{$this->summary['count']} shipment(s) are past their payment date and owe \$".number_format($this->summary['total'], 2).' in total.');

        if ($this->summary['late_fees'] > 0) {
            $mail->line('Late fees charged and still in those balances: $'.number_format($this->summary['late_fees'], 2).'.');
        }

        $this->list($mail, 'Became overdue in the last week', $this->newlyOverdue);
        $this->list($mail, 'Largest overdue balances', $this->largest);

        return $mail
            ->action('Open the admin', url('/admin'))
            ->line('See Finance → Payment Defaulters to send a reminder, record a payment or waive a fee.');
    }

    /**
     * @param  list<string>  $lines
     */
    private function list(MailMessage $mail, string $heading, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $mail->line("**{$heading}**");

        foreach ($lines as $line) {
            $mail->line($line);
        }
    }
}
