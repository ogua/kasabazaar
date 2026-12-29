<?php

namespace App\Services\Billing;

use App\Enums\TaxTreatment;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Collection;

/**
 * Works out the import duty and taxes on a shipment from its items and puts them on the bill.
 *
 * Goods are taxed on the value the customer declared, or the item type's typical value when
 * none was given (flagged for staff as assumed). A vehicle's tax is only an estimate, payable
 * when it is cleared, until staff enter what customs actually assessed.
 */
class ShipmentTaxService
{
    /**
     * The tax on a set of item lines. Used live by the shipment form, before anything is saved.
     *
     * @param  iterable<int|string, array{product_id?: ?string, quantity?: mixed, declared_value?: mixed, is_vehicle?: mixed}>  $lines
     * @param  array<string, float>  $rates
     * @param  Collection<string, Product>|null  $products  keyed by id, with itemType loaded
     * @return array{goods_tax: float, vehicle_estimate: float, goods_value: float, assumed: int, missing: int, lines: array<int|string, array{taxable_value: float, duty_percent: float, tax: float, billed: bool, assumed: bool}>}
     */
    public static function calculate(iterable $lines, TaxTreatment $treatment, array $rates, ?Collection $products = null): array
    {
        $lines = collect($lines);
        $products ??= Product::query()
            ->with('itemType')
            ->findMany($lines->pluck('product_id')->filter()->unique()->values())
            ->keyBy('id');

        $result = ['goods_tax' => 0.0, 'vehicle_estimate' => 0.0, 'goods_value' => 0.0, 'assumed' => 0, 'missing' => 0, 'lines' => []];

        foreach ($lines as $key => $line) {
            $type = $products->get($line['product_id'] ?? null)?->itemType;
            $isGoods = $type?->is_goods ?? true;
            $isVehicle = (bool) ($line['is_vehicle'] ?? false) || ($type?->is_vehicle ?? false);
            $dutyPercent = (float) ($type?->duty_percent ?? config('billing.default_duty_percent'));

            $declared = $line['declared_value'] ?? null;
            $assumed = $isGoods && blank($declared);
            $value = match (true) {
                ! $isGoods => 0.0,
                $assumed => round((float) ($type?->typical_value_usd ?? 0) * max(1, (int) ($line['quantity'] ?? 1)), 2),
                default => max((float) $declared, 0),
            };

            $tax = ImportTaxCalculator::breakdown($value, $dutyPercent, $treatment, $rates, $isVehicle)['total'];

            $result['lines'][$key] = [
                'taxable_value' => $value,
                'duty_percent' => $dutyPercent,
                'tax' => $tax,
                'billed' => ! $isVehicle,
                'assumed' => $assumed && $value > 0,
            ];

            $result['goods_value'] += $value;
            $result[$isVehicle ? 'vehicle_estimate' : 'goods_tax'] += $tax;
            $result['assumed'] += (int) ($assumed && $value > 0);
            $result['missing'] += (int) ($assumed && $value <= 0 && filled($line['product_id'] ?? null));
        }

        foreach (['goods_tax', 'vehicle_estimate', 'goods_value'] as $sum) {
            $result[$sum] = round($result[$sum], 2);
        }

        return $result;
    }

    /**
     * What goes on the bill: nothing until the shipment has a price (a pickup is booked before
     * it is priced), otherwise the goods tax plus any vehicle duty customs has assessed.
     */
    public static function billable(float $goodsTax, float $vehicleTaxBilled, float $shippingCost): float
    {
        return $shippingCost > 0 ? round($goodsTax + $vehicleTaxBilled, 2) : 0.0;
    }

    /**
     * Recalculate a saved shipment's tax and move its total by the difference, so a total staff
     * typed by hand keeps whatever else they put in it. Does nothing to a shipment from before
     * the start date.
     */
    public function apply(Shipment $shipment): void
    {
        if (! BillingSettings::taxes($shipment)) {
            return;
        }

        $rates = $shipment->tax_rates ?: BillingSettings::taxRates();
        $treatment = $shipment->tax_treatment instanceof TaxTreatment ? $shipment->tax_treatment : TaxTreatment::Personal;
        $items = $shipment->items()->with('product.itemType')->get();

        $calculation = self::calculate(
            $items->mapWithKeys(fn (ShipmentItem $item): array => [$item->id => $item->only(['product_id', 'quantity', 'declared_value', 'is_vehicle'])]),
            $treatment,
            $rates,
            $items->pluck('product')->filter()->keyBy('id'),
        );

        foreach ($items as $item) {
            $line = $calculation['lines'][$item->id];

            $item->forceFill([
                'taxable_value' => $line['taxable_value'],
                'duty_percent' => $line['duty_percent'],
                'tax_amount' => $line['tax'],
                'tax_billed' => $line['billed'],
            ]);

            if ($item->isDirty()) {
                $item->saveQuietly();
            }
        }

        $before = (float) $shipment->import_tax;
        $vehicleTax = (float) $shipment->vehicle_tax_billed;
        $after = $shipment->import_tax_overridden
            ? $before
            : self::billable($calculation['goods_tax'], $vehicleTax, (float) $shipment->shipping_cost);

        $shipment->forceFill([
            'tax_rates' => $rates,
            'import_tax' => $after,
            'import_tax_estimate_unbilled' => $vehicleTax > 0 || $shipment->import_tax_overridden ? 0 : $calculation['vehicle_estimate'],
        ]);

        if (abs($after - $before) >= 0.005) {
            $shipment->total = max(round((float) $shipment->total + $after - $before, 2), 0);
            $shipment->auditAs('import_tax_applied', "Import duty & taxes on shipment {$shipment->shipping_reference}: \$".number_format($after, 2), [
                'goods_value' => $calculation['goods_value'],
                'treatment' => $treatment->value,
            ]);
        }

        if ($shipment->isDirty()) {
            $shipment->save();
        }
    }
}
