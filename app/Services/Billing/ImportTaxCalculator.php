<?php

namespace App\Services\Billing;

use App\Enums\TaxTreatment;

/**
 * Import duty and taxes on goods arriving in Ghana. Pure arithmetic: the shipment form, the
 * invoice and the public estimator all use it with whichever rates apply to them.
 */
class ImportTaxCalculator
{
    /**
     * Vehicles are always worked out at the full rates, whatever the rest of the shipment is.
     *
     * @param  array<string, float>  $rates  as BillingSettings::taxRates()
     * @return array{duty: float, levies: float, nhil_getfund: float, vat: float, total: float}
     */
    public static function breakdown(float $value, float $dutyPercent, TaxTreatment $treatment, array $rates, bool $isVehicle = false): array
    {
        $value = max($value, 0);

        if ($treatment === TaxTreatment::Exempt || $value === 0.0) {
            return ['duty' => 0.0, 'levies' => 0.0, 'nhil_getfund' => 0.0, 'vat' => 0.0, 'total' => 0.0];
        }

        if ($treatment === TaxTreatment::Personal && ! $isVehicle) {
            $duty = self::percent($value, $rates['personal'] ?? 0);

            return ['duty' => $duty, 'levies' => 0.0, 'nhil_getfund' => 0.0, 'vat' => 0.0, 'total' => $duty];
        }

        $levyPercent = ($rates['ecowas'] ?? 0) + ($rates['au'] ?? 0) + ($rates['exim'] ?? 0) + ($rates['special_import'] ?? 0)
            + ($isVehicle ? ($rates['vehicle_exam'] ?? 0) : 0);

        $duty = self::percent($value, $dutyPercent);
        $levies = self::percent($value, $levyPercent);
        $nhilGetfund = self::percent($value + $duty, ($rates['nhil'] ?? 0) + ($rates['getfund'] ?? 0));
        $vat = self::percent($value + $duty + $nhilGetfund, $rates['vat'] ?? 0);

        return [
            'duty' => $duty,
            'levies' => $levies,
            'nhil_getfund' => $nhilGetfund,
            'vat' => $vat,
            'total' => round($duty + $levies + $nhilGetfund + $vat, 2),
        ];
    }

    private static function percent(float $amount, float $percent): float
    {
        return round($amount * $percent / 100, 2);
    }
}
