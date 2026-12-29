<?php

namespace App\Services\Estimator;

use App\Enums\TaxTreatment;
use App\Models\ItemType;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\ImportTaxCalculator;
use Illuminate\Support\Collection;

/**
 * Prices a visitor's item list for the public tools: shipping, import tax and container space
 * together. The browser only ever sends item types, sizes, quantities and goods values;
 * every price comes from the item types staff maintain.
 */
class ShippingEstimator
{
    /** The type whose size, weight and price are the ceiling for pricing a custom item. */
    private const LARGEST_CUSTOM_ITEM = 'pallet';

    /** @var Collection<string, ItemType>|null */
    private ?Collection $types = null;

    public function __construct(private ContainerFillCalculator $containers) {}

    /**
     * Item types a visitor can pick, keyed by slug.
     *
     * @return Collection<string, ItemType>
     */
    public function types(): Collection
    {
        return $this->types ??= ItemType::query()->forWebsite()->get()->keyBy('slug');
    }

    /**
     * What the browser needs to draw the item picker.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogue(): array
    {
        return $this->types()->map(fn (ItemType $type): array => [
            'slug' => $type->slug,
            'name' => $type->name,
            'group' => $type->group,
            'icon' => $type->icon ?: 'fa-box',
            'size' => [$type->length_in, $type->width_in, $type->height_in],
            'weight' => $type->weight_lb,
            'price' => $type->price_usd > 0 ? $type->price_usd : null,
            'value' => $type->typical_value_usd,
            'featured' => $type->is_featured,
        ])->values()->all();
    }

    /**
     * Rules for an item list, shared by the estimate endpoint and the quote form.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.type' => ['nullable', 'string', 'max:60'],
            'items.*.name' => ['nullable', 'string', 'max:80'],
            'items.*.length' => ['required_without:items.*.type', 'nullable', 'numeric', 'between:1,600'],
            'items.*.width' => ['required_without:items.*.type', 'nullable', 'numeric', 'between:1,600'],
            'items.*.height' => ['required_without:items.*.type', 'nullable', 'numeric', 'between:1,600'],
            'items.*.weight' => ['nullable', 'numeric', 'between:0,60000'],
            'items.*.qty' => ['required', 'integer', 'between:1,999'],
            'items.*.value' => ['nullable', 'numeric', 'between:0,1000000'],
            'treatment' => ['nullable', 'in:personal,commercial'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items  validated with rules()
     * @return array<string, mixed>
     */
    public function estimate(array $items, TaxTreatment $treatment = TaxTreatment::Personal): array
    {
        $rates = BillingSettings::taxRates();
        $lines = collect($items)
            ->map(fn (array $item, int $index): ?array => $this->line($item, $index))
            ->filter()
            ->values();

        $taxFor = fn (array $line, TaxTreatment $as): array => ImportTaxCalculator::breakdown($line['value'], $line['duty_percent'], $as, $rates, $line['is_vehicle']);
        $lines = $lines->map(fn (array $line): array => [...$line, 'tax' => $taxFor($line, $treatment)]);
        $goods = $lines->where('is_vehicle', false);

        $shipping = round($lines->sum('price'), 2);
        $goodsTax = round($goods->sum('tax.total'), 2);
        $taxBilled = BillingSettings::taxEnabled() ? $goodsTax : 0.0;

        return [
            'lines' => $lines->all(),
            'totals' => [
                'pieces' => $lines->sum('qty'),
                'shipping' => $shipping,
                'unpriced' => $lines->whereNull('price')->count(),
                'goods_value' => round($goods->sum('value'), 2),
                'tax' => $goodsTax,
                'tax_billed' => $taxBilled,
                'vehicle_tax' => round($lines->where('is_vehicle', true)->sum('tax.total'), 2),
                'estimate' => round($shipping + $taxBilled, 2),
                'cubic_feet' => round($lines->sum('cubic_feet'), 1),
                'cubic_metres' => round($lines->sum('cubic_feet') * 0.0283168, 2),
                'weight_lb' => round($lines->sum('weight_lb')),
                'weight_kg' => round($lines->sum('weight_lb') * 0.453592),
            ],
            'tax' => [
                'treatment' => $treatment->value,
                'parts' => collect(['duty', 'levies', 'nhil_getfund', 'vat'])
                    ->mapWithKeys(fn (string $part): array => [$part => round($goods->sum("tax.{$part}"), 2)])
                    ->all(),
                'personal' => round($goods->sum(fn (array $line): float => $taxFor($line, TaxTreatment::Personal)['total']), 2),
                'commercial' => round($goods->sum(fn (array $line): float => $taxFor($line, TaxTreatment::Commercial)['total']), 2),
                'starts' => now()->lessThan(BillingSettings::effectiveFrom()) ? BillingSettings::effectiveFrom()->format('j F Y') : null,
            ],
            ...$this->containers->fill($lines, $this->types()->where('is_featured', true)),
        ];
    }

    /**
     * The estimate as label => text, for the quote request staff receive.
     *
     * @param  array<string, mixed>  $estimate
     * @return array<string, string>
     */
    public static function summary(array $estimate): array
    {
        $money = fn (float $amount): string => '$'.number_format($amount, 2);
        $totals = $estimate['totals'];

        return array_filter([
            'Items' => collect($estimate['lines'])
                ->map(fn (array $line): string => sprintf(
                    '%d x %s%s (%s; goods value %s%s)',
                    $line['qty'],
                    $line['name'],
                    $line['custom'] ? ' ['.implode(' x ', $line['size']).' in, '.$line['weight_each'].' lb each]' : '',
                    $line['price'] === null ? 'needs a price' : $money($line['price']),
                    $money($line['value']),
                    $line['value_assumed'] ? ' assumed' : '',
                ))
                ->implode('; '),
            'Shipping shown' => $money($totals['shipping']).($totals['unpriced'] ? " plus {$totals['unpriced']} item(s) to price" : ''),
            'Import duty & taxes shown' => $money($totals['tax_billed']).' ('.$estimate['tax']['treatment'].')',
            'Vehicle duty shown, payable on clearance' => $totals['vehicle_tax'] > 0 ? $money($totals['vehicle_tax']) : '',
            'Total estimate shown' => $money($totals['estimate']),
            'Volume and weight' => "{$totals['cubic_feet']} cu ft, ".number_format($totals['weight_lb']).' lb',
        ]);
    }

    /**
     * One priced line, or null when the item type is not (or no longer) offered.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function line(array $item, int $index): ?array
    {
        $type = filled($item['type'] ?? null) ? $this->types()->get($item['type']) : null;
        if (filled($item['type'] ?? null) && $type === null) {
            return null;
        }

        $qty = (int) $item['qty'];
        $size = $type
            ? [$type->length_in, $type->width_in, $type->height_in]
            : [(float) $item['length'], (float) $item['width'], (float) $item['height']];
        $weight = $type ? (float) $type->weight_lb : (float) ($item['weight'] ?? 0);
        $cubicFeet = array_product($size) / ItemType::CUBIC_INCHES_PER_CUBIC_FOOT;
        $priceEach = $type ? ($type->price_usd > 0 ? $type->price_usd : null) : $this->customPrice($cubicFeet, $weight, max($size));

        $valueGiven = isset($item['value']) && $item['value'] !== '';

        return [
            'index' => $index,
            'type' => $type?->slug,
            'custom' => $type === null,
            'name' => $type->name ?? (trim((string) ($item['name'] ?? '')) ?: 'Custom item'),
            'group' => $type->group ?? 'other',
            'icon' => $type?->icon ?: 'fa-box',
            'qty' => $qty,
            'size' => $size,
            'weight_each' => $weight,
            'weight_lb' => $weight * $qty,
            'cubic_feet' => round($cubicFeet * $qty, 3),
            'stackable' => $type->stackable ?? true,
            'is_vehicle' => $type->is_vehicle ?? false,
            'price_each' => $priceEach,
            'price' => $priceEach === null ? null : round($priceEach * $qty, 2),
            'value' => round($valueGiven ? (float) $item['value'] : (float) ($type->typical_value_usd ?? 0) * $qty, 2),
            'value_assumed' => ! $valueGiven,
            'duty_percent' => (float) ($type->duty_percent ?? config('billing.default_duty_percent')),
        ];
    }

    /**
     * Price for a size that is not in the list: our usual rate per cubic foot for packed boxes
     * and barrels, never under the cheapest of them nor over a loaded pallet. Anything bigger,
     * heavier or longer than a pallet is priced by staff.
     */
    private function customPrice(float $cubicFeet, float $weight, float $longestSide): ?float
    {
        $packed = $this->types()->filter(fn (ItemType $type): bool => $type->group === 'boxes' && $type->price_usd > 0);
        $pallet = $this->types()->get(self::LARGEST_CUSTOM_ITEM);

        if ($packed->isEmpty()) {
            return null;
        }

        $tooBig = $pallet && ($cubicFeet > $pallet->cubicFeet() || $weight > $pallet->weight_lb);
        if ($tooBig || $longestSide > 120) {
            return null;
        }

        $price = $cubicFeet * $packed->map(fn (ItemType $type): float => $type->price_usd / $type->cubicFeet())->median();
        $ceiling = $pallet?->price_usd > 0 ? $pallet->price_usd : INF;

        return (float) round(min(max($price, $packed->min('price_usd')), $ceiling));
    }
}
