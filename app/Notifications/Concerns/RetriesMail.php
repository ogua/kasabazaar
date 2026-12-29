<?php

namespace App\Notifications\Concerns;

use App\Jobs\Middleware\RetryOnlyMail;

/**
 * Tries a queued email again when the mail server drops the connection or is briefly
 * unavailable: after 1, 5, 15 and 30 minutes. Each channel is its own job, and
 * {@see RetryOnlyMail} keeps texts and WhatsApp messages to a single attempt.
 */
trait RetriesMail
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 1800];

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new RetryOnlyMail($channel)];
    }
}
