<?php

namespace App\Services\Billing;

use App\Models\Shipment;
use App\Service\SystemSetting;
use Illuminate\Support\Carbon;

/**
 * Import tax and late-fee rules: what staff saved on the "Tax & Late Fees" page
 * (SystemSetting group "billing"), falling back to config/billing.php.
 */
class BillingSettings
{
    public const GROUP = 'billing';

    /** @var array<string, string> */
    public const TAX_RATE_LABELS = [
        'personal' => 'Personal effects rate',
        'vat' => 'VAT',
        'nhil' => 'NHIL',
        'getfund' => 'GETFund levy',
        'ecowas' => 'ECOWAS levy',
        'au' => 'African Union levy',
        'exim' => 'EXIM levy',
        'special_import' => 'Special import levy',
        'vehicle_exam' => 'Vehicle examination fee',
    ];

    public static function effectiveFrom(): Carbon
    {
        return Carbon::parse(self::get('effective_from', config('billing.effective_from')))->startOfDay();
    }

    public static function taxEnabled(): bool
    {
        return (bool) self::get('tax_enabled', config('billing.tax_enabled'));
    }

    public static function lateFeeEnabled(): bool
    {
        return (bool) self::get('late_fee_enabled', config('billing.late_fee_enabled'));
    }

    public static function lateFeePercent(): float
    {
        return (float) self::get('late_fee_percent', config('billing.late_fee_percent'));
    }

    public static function lateFeeDays(): int
    {
        return max(1, (int) self::get('late_fee_days', config('billing.late_fee_days')));
    }

    /**
     * @return array<string, float>
     */
    public static function taxRates(): array
    {
        return collect(config('billing.tax_rates'))
            ->map(fn (float $default, string $key): float => (float) self::get("tax_rate_{$key}", $default))
            ->all();
    }

    /**
     * Whether the 2027 rules (item tax, due date, late fee, reminders) cover a shipment.
     * One not saved yet counts as created now.
     */
    public static function covers(?Shipment $shipment): bool
    {
        return ($shipment?->created_at ?? now())->greaterThanOrEqualTo(self::effectiveFrom());
    }

    public static function taxes(?Shipment $shipment): bool
    {
        return self::taxEnabled() && self::covers($shipment);
    }

    /**
     * Values are stored as strings so an "off" switch is not read back as a missing setting.
     */
    public static function set(string $key, mixed $value): void
    {
        SystemSetting::set("billing_{$key}", is_bool($value) ? (string) (int) $value : (string) $value, self::GROUP);
    }

    private static function get(string $key, mixed $default): mixed
    {
        $value = SystemSetting::get("billing_{$key}");

        return blank($value) ? $default : $value;
    }
}
