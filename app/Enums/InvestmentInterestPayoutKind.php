<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an interest payout came from. Only Scheduled payouts are a new interest
 * cost: the other two pay out interest that was already credited (and expensed).
 */
enum InvestmentInterestPayoutKind: string implements HasColor, HasLabel
{
    /** A loan's periodic payment from its schedule. */
    case Scheduled = 'scheduled';

    /** An investment's posted interest, paid out in cash instead of compounded. */
    case PostedInterest = 'posted_interest';

    /** Interest owed from an earlier arrangement, paid as funds allow. */
    case CarriedOver = 'carried_over';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Scheduled => 'Scheduled payment',
            self::PostedInterest => 'Posted interest',
            self::CarriedOver => 'Interest carried over',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Scheduled => 'gray',
            self::PostedInterest => 'info',
            self::CarriedOver => 'warning',
        };
    }
}
