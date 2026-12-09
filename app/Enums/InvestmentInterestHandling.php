<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What happens to a compounding investment's interest when it is posted. Loans
 * always pay interest in cash on their own schedule and ignore this setting.
 */
enum InvestmentInterestHandling: string implements HasDescription, HasLabel
{
    case Compound = 'compound';
    case PayOut = 'payout';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Compound => 'Add to balance (compound)',
            self::PayOut => 'Pay out in cash',
        };
    }

    public function getDescription(): ?string
    {
        return match ($this) {
            self::Compound => 'Interest is added to the balance at each posting and earns interest itself.',
            self::PayOut => 'Each posting creates an interest payout for staff to pay. The balance stays at the principal.',
        };
    }
}
