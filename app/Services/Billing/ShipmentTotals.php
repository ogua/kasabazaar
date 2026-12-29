<?php

namespace App\Services\Billing;

/**
 * The one formula for what a customer owes on a shipment. Every screen, API and service that
 * prices a shipment goes through here, so no part of the bill can be dropped by one of them.
 */
class ShipmentTotals
{
    /**
     * A discount can bring the bill down to zero but never below it, and never eats into a
     * late fee already charged.
     */
    public static function compute(
        float $subtotal,
        float $discount = 0,
        float $insurance = 0,
        float $vat = 0,
        float $importTax = 0,
        float $lateFee = 0,
    ): float {
        return round(max($subtotal - $discount + $insurance + $vat + $importTax, 0) + $lateFee, 2);
    }

    public static function vat(float $subtotal, float $percentage): float
    {
        return round($subtotal * $percentage / 100, 2);
    }
}
