<?php

namespace App\Notifications;

use App\Models\Shipment;
use App\Models\ShipmentPaymentAttempt;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\Channels\WhatsappChannel;
use App\Notifications\Concerns\RetriesMail;
use App\Notifications\Messages\WhatsappTemplateMessage;
use App\Services\Billing\BillingSettings;
use App\Services\Whatsapp\WhatsappSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One notification for every point in a shipment's life where the client (and,
 * on dispatch/delivery, the receivers) should hear from us: creation, each
 * status change, an MSC tracking number becoming available, and every payment.
 *
 * It is delivered over email plus WhatsApp or SMS to on-demand routes built by
 * {@see \App\Services\ShipmentNotifier}. In-app / push notifications stay with
 * the dedicated notifications fired from the observers.
 */
class ShipmentAlert extends Notification implements ShouldQueue
{
    use Queueable, RetriesMail;

    /** Events that ask for money rather than report on the shipment. */
    public const PAYMENT_DEMANDS = ['payment_reminder', 'payment_due', 'late_fee_applied', 'payment_overdue'];

    private ?ShipmentPaymentAttempt $paymentAttempt = null;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public Shipment $shipment,
        public string $event,
        public array $context = [],
    ) {
        $this->afterCommit = true;
    }

    public function via(object $notifiable): array
    {
        $channels = [];

        if ($notifiable->routeNotificationFor('mail')) {
            $channels[] = 'mail';
        }

        // ShipmentNotifier routes the phone as either 'whatsapp' or 'sms', never both.
        if ($notifiable->routeNotificationFor('whatsapp')) {
            $channels[] = WhatsappChannel::class;
        } elseif ($notifiable->routeNotificationFor('sms')) {
            $channels[] = SmsChannel::class;
        }

        return $channels;
    }

    /**
     * The WhatsApp event (template mapping key in WhatsappSettings) a shipment event goes out as.
     */
    public static function whatsappEventFor(string $event): string
    {
        return match (true) {
            str_starts_with($event, 'status:') => 'status',
            in_array($event, ['container_cleared', 'container_update'], true) => 'container_update',
            in_array($event, self::PAYMENT_DEMANDS, true) => 'payment_reminder',
            default => $event,
        };
    }

    public function toWhatsapp(object $notifiable): ?WhatsappTemplateMessage
    {
        $shipment = $this->shipment;
        $name = $this->context['recipient_name'] ?? 'there';
        $ref = $shipment->shipping_reference ?? $shipment->tracking_number ?? 'your shipment';
        $event = self::whatsappEventFor($this->event);
        $balance = (float) $shipment->outstanding_balance;

        $params = match ($event) {
            'created' => [$name, $ref],
            'status' => [$name, $ref, $this->statusLabel(), $balance > 0 ? 'USD '.number_format($balance, 2) : 'None'],
            'msc_updated' => [$name, $ref, $shipment->msc_tracking_number],
            'container_update' => [$name, $ref, $this->headline().$this->noteSuffix()],
            'payment_received' => [$name, $this->paymentAmount() ?? 'your payment', $ref],
            'payment_reminder' => [$name, $ref, 'USD '.number_format($balance, 2), $this->sentence()],
            default => null,
        };

        if ($params === null) {
            return null;
        }

        return new WhatsappTemplateMessage(
            sender: WhatsappSettings::SENDER_LOGISTICS,
            event: $event,
            params: $params,
            buttonUrlSuffix: $shipment->public_view_token,
            reference: $ref,
        );
    }

    public function toMail(object $notifiable): MailMessage
    {
        $shipment = $this->shipment;
        $ref = $shipment->shipping_reference ?? $shipment->tracking_number ?? 'your shipment';

        $mail = (new MailMessage)
            ->subject($this->headline().' — '.$ref)
            ->greeting('Hi '.($this->context['recipient_name'] ?? 'there').',')
            ->line($this->sentence());

        if ($shipment->tracking_number) {
            $mail->line('Tracking number: **'.$shipment->tracking_number.'**');
        }

        if ($shipment->msc_tracking_number) {
            $mail->line('MSC tracking number: **'.$shipment->msc_tracking_number.'**')
                ->line('[Track your container live on MSC]('.$shipment->mscTrackingUrl().')');
        }

        $balance = (float) $shipment->outstanding_balance;

        $mail->line('Total: USD '.number_format((float) $shipment->total, 2)
            .'  |  Paid: USD '.number_format((float) $shipment->amount_paid, 2)
            .'  |  Balance: USD '.number_format($balance, 2));

        if ($this->receiptUrl()) {
            $attempt = $this->paymentAttempt();
            if ((float) $attempt->fee_usd > 0) {
                $mail->line('Credited to your shipment: USD '.number_format((float) $attempt->amount_usd, 2)
                    .'  |  Transaction charge: USD '.number_format((float) $attempt->fee_usd, 2)
                    .'  |  Total charged: USD '.number_format($attempt->totalUsd(), 2));
            }

            $mail->line('Payment reference: **'.$this->context['payment']->payment_ref.'**')
                ->action('View & verify your receipt', $this->receiptUrl());
        } elseif ($this->portalUrl()) {
            $mail->action($balance > 0 ? 'View shipment & pay balance' : 'View shipment activity', $this->portalUrl());
        }

        return $mail->line('Thank you for shipping with KASAROSE LOGISTICS.');
    }

    public function toSms(object $notifiable): string
    {
        $shipment = $this->shipment;
        $ref = $shipment->shipping_reference ?? $shipment->tracking_number ?? 'shipment';
        $balance = (float) $shipment->outstanding_balance;

        $parts = ["KASAROSE LOGISTICS: {$ref} - {$this->sentence()}"];

        if ($this->event === 'msc_updated' && $shipment->msc_tracking_number) {
            $parts[] = "MSC no: {$shipment->msc_tracking_number}. Live: ".$shipment->mscTrackingUrl();
        }

        if ($balance > 0) {
            $parts[] = 'Balance USD '.number_format($balance, 2).'.';
        }

        if ($this->receiptUrl()) {
            $parts[] = 'Ref '.$this->context['payment']->payment_ref.'. Verify receipt: '.$this->receiptUrl();
        } elseif ($this->portalUrl()) {
            $parts[] = 'Details & pay: '.$this->portalUrl();
        }

        $parts[] = 'Reply STOP to opt out, HELP for help.';

        return implode(' ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'shipment_id' => $this->shipment->id,
            'reference' => $this->shipment->shipping_reference,
        ];
    }

    private function portalUrl(): ?string
    {
        return $this->shipment->public_view_token
            ? route('public-shipment-view', $this->shipment->public_view_token)
            : null;
    }

    /**
     * The public receipt page for an online payment. A receipt may also reach
     * whoever paid (possibly a receiver), so it links there rather than to the
     * sender's shipment portal.
     */
    private function receiptUrl(): ?string
    {
        $attempt = $this->paymentAttempt();

        return $attempt ? route('tracking-payment.show', $attempt->reference) : null;
    }

    private function headline(): string
    {
        return match ($this->event) {
            'created' => 'Shipment created',
            'status:pending' => 'Shipment booked',
            'status:pickup' => 'Out for pickup',
            'status:warehouse' => 'At our warehouse',
            'status:loaded' => 'Shipment loaded',
            'status:shipped' => 'Shipment shipped',
            'status:in_transit' => 'Shipment in transit',
            'status:port' => 'Arrived at port in Ghana',
            'status:sorting' => 'Shipment being sorted',
            'status:delivered' => 'Shipment delivered',
            'status:received' => 'Shipment received',
            'status:cancelled' => 'Shipment cancelled',
            'msc_updated' => 'Container tracking available',
            'container_cleared' => 'Container cleared',
            'container_update' => 'Container update',
            'payment_received' => 'Payment received',
            'payment_reminder' => 'Payment reminder',
            'payment_due' => 'Payment due today',
            'late_fee_applied' => 'Late payment fee added',
            'payment_overdue' => 'Payment overdue',
            default => 'Shipment update',
        };
    }

    private function sentence(): string
    {
        return match ($this->event) {
            'created' => 'Your shipment has been created. You can track it and make payments any time from the link below.',
            'status:pending' => 'Your shipment has been booked and logged.',
            'status:pickup' => 'Your shipment is out for pickup.',
            'status:warehouse' => 'Your shipment has arrived at our warehouse.',
            'status:loaded' => 'Your shipment has been loaded for dispatch.',
            'status:shipped' => 'Your shipment has been shipped.',
            'status:in_transit' => 'Your shipment is now in transit to Ghana.',
            'status:port' => 'Your shipment has arrived at the harbour / port in Ghana.',
            'status:sorting' => 'Your shipment is being sorted for delivery.',
            'status:delivered' => 'Your shipment is out for delivery / has been delivered.',
            'status:received' => 'Your shipment has been received. Thank you for shipping with us.',
            'status:cancelled' => 'Your shipment has been cancelled. Please contact us if this is unexpected.',
            'msc_updated' => 'An MSC tracking number has been added to your shipment so you can follow it in real time.',
            'container_cleared' => 'Your container has cleared customs.'.$this->noteSuffix(),
            'container_update' => 'Your container clearance status has been updated.'.$this->noteSuffix(),
            'payment_received' => $this->paymentSentence(),
            'payment_reminder', 'payment_due', 'late_fee_applied', 'payment_overdue' => $this->paymentDemandSentence(),
            default => 'There is an update on your shipment.',
        };
    }

    private function noteSuffix(): string
    {
        $note = trim((string) ($this->context['note'] ?? ''));

        return $note === '' ? '' : ' Note: '.$note;
    }

    private function paymentDemandSentence(): string
    {
        $shipment = $this->shipment;
        $dueOn = $shipment->payment_due_at?->format('M j, Y');
        $percent = rtrim(rtrim(number_format(BillingSettings::lateFeePercent(), 2), '0'), '.');
        $feeAhead = $dueOn && BillingSettings::lateFeeEnabled() && $shipment->late_fee_waived_at === null && (float) $shipment->late_fee <= 0;

        return match ($this->event) {
            'payment_due' => 'Payment for your shipment is due today.'
                .($feeAhead ? " Pay in full today to avoid a one-time {$percent}% late fee." : ''),
            'late_fee_applied' => "Payment was due on {$dueOn}. As stated on your invoice, a one-time late fee of USD "
                .number_format((float) $shipment->late_fee, 2).' has been added.',
            'payment_overdue' => $dueOn
                ? "Payment for your shipment was due on {$dueOn} and is overdue. Please pay the balance, or contact us to agree a plan."
                : 'The balance on your shipment is overdue. Please pay it, or contact us to agree a plan.',
            default => $dueOn
                ? "A friendly reminder that the balance on your shipment is due by {$dueOn}."
                    .($feeAhead ? " A one-time {$percent}% late fee applies to any balance after that date." : '')
                : 'A friendly reminder that there is a balance to pay on your shipment.',
        };
    }

    private function paymentSentence(): string
    {
        $amount = $this->paymentAmount();

        if (! $amount) {
            return 'We have received a payment on your shipment. Thank you.';
        }

        $fee = (float) ($this->paymentAttempt()?->fee_usd ?? 0);

        return $fee > 0
            ? "We have received your payment of {$amount} (plus a USD ".number_format($fee, 2).' transaction charge). Thank you.'
            : "We have received your payment of {$amount}. Thank you.";
    }

    /**
     * The online checkout behind this payment, when it was paid through Paystack.
     */
    private function paymentAttempt(): ?ShipmentPaymentAttempt
    {
        $payment = $this->context['payment'] ?? null;

        if ($this->event !== 'payment_received' || ! $payment || blank($payment->payment_ref)) {
            return null;
        }

        return $this->paymentAttempt ??= ShipmentPaymentAttempt::where('reference', $payment->payment_ref)->first();
    }

    private function paymentAmount(): ?string
    {
        $payment = $this->context['payment'] ?? null;

        return $payment ? 'USD '.number_format((float) ($payment->amount_usd ?? $payment->amount), 2) : null;
    }

    private function statusLabel(): string
    {
        return match ($this->event) {
            'status:pending' => 'booked',
            'status:pickup' => 'out for pickup',
            'status:warehouse' => 'at our warehouse',
            'status:loaded' => 'loaded',
            'status:shipped' => 'shipped',
            'status:in_transit' => 'in transit',
            'status:port' => 'at the port in Ghana',
            'status:sorting' => 'being sorted',
            'status:delivered' => 'delivered',
            'status:received' => 'received',
            'status:cancelled' => 'cancelled',
            default => str_replace('status:', '', $this->event),
        };
    }
}
