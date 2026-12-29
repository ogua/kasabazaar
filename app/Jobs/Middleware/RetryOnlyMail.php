<?php

namespace App\Jobs\Middleware;

use Closure;
use Illuminate\Notifications\SendQueuedNotifications;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Lets a queued notification be retried only when that is safe and useful: an email the
 * mail server did not take because of a passing fault. A text or WhatsApp message may
 * have gone out before the error, so it is never sent again, and an outright refusal
 * (SMTP 5xx, such as "spam message rejected") would only be refused again.
 */
class RetryOnlyMail
{
    public function __construct(public string $channel) {}

    public function handle(SendQueuedNotifications $job, Closure $next): void
    {
        if ($this->channel !== 'mail' && $job->attempts() > 1) {
            $job->fail('Not sent again: the first attempt may already have been delivered.');

            return;
        }

        try {
            $next($job);
        } catch (Throwable $e) {
            if ($this->isWorthRetrying($e)) {
                throw $e;
            }

            $job->fail($e);
        }
    }

    private function isWorthRetrying(Throwable $e): bool
    {
        return $this->channel === 'mail'
            && $e instanceof TransportExceptionInterface
            && ! ($e->getCode() >= 500 && $e->getCode() < 600);
    }
}
