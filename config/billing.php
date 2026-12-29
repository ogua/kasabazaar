<?php

/*
 * Starting values for import tax and late fees. Staff change them on the "Tax & Late Fees"
 * page, which stores them in the settings table; see App\Services\Billing\BillingSettings.
 */
return [
    // Shipments created on or after this date are taxed and can be charged a late fee.
    'effective_from' => '2027-01-01',

    'tax_enabled' => true,

    /*
     * Percentages. The commercial rates are applied the way customs builds them up: levies
     * and duty on the goods value, NHIL and GETFund on value plus duty, VAT on all of that.
     */
    'tax_rates' => [
        'personal' => 10.0,
        'vat' => 15.0,
        'nhil' => 2.5,
        'getfund' => 2.5,
        'ecowas' => 0.5,
        'au' => 0.2,
        'exim' => 0.75,
        'special_import' => 2.0,
        'vehicle_exam' => 1.0,
    ],

    // Duty used for commercial goods whose product has no item type yet.
    'default_duty_percent' => 20.0,

    'late_fee_enabled' => true,
    'late_fee_percent' => 1.5,
    'late_fee_days' => 30,

    // Hours past the end of the due day (UTC) before a fee applies, so the day has
    // finished for customers in every US time zone.
    'late_fee_grace_hours' => 12,
];
