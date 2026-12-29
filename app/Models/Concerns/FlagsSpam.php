<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For website submissions that may be held as suspected spam. `spam_reason` says why;
 * null means the submission is treated as genuine. Held submissions are never deleted.
 */
trait FlagsSpam
{
    public function scopeSuspectedSpam(Builder $query): Builder
    {
        return $query->whereNotNull('spam_reason');
    }

    public function scopeNotSpam(Builder $query): Builder
    {
        return $query->whereNull('spam_reason');
    }

    public function isSuspectedSpam(): bool
    {
        return filled($this->spam_reason);
    }
}
