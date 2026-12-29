<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\ItemTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of thing people ship: its usual size and weight, guide price, usual goods value and
 * duty rate. Feeds the website tools, the container fill figures and import tax.
 */
class ItemType extends Model
{
    /** @use HasFactory<ItemTypeFactory> */
    use Auditable, HasFactory, HasUuids;

    public const CUBIC_INCHES_PER_CUBIC_FOOT = 1728;

    /** @var array<string, string> */
    public const GROUPS = [
        'boxes' => 'Boxes, totes & barrels',
        'food' => 'Food & groceries',
        'electronics' => 'TVs & electronics',
        'appliances' => 'Appliances',
        'furniture' => 'Furniture & bedding',
        'vehicles' => 'Vehicles & parts',
        'other' => 'Other items',
    ];

    protected static string $auditLog = 'shipments';

    /** @var list<string> */
    protected static array $auditHighRisk = ['price_usd', 'duty_percent', 'typical_value_usd'];

    protected function casts(): array
    {
        return [
            'length_in' => 'float',
            'width_in' => 'float',
            'height_in' => 'float',
            'weight_lb' => 'float',
            'price_usd' => 'float',
            'typical_value_usd' => 'float',
            'duty_percent' => 'float',
            'stackable' => 'boolean',
            'is_vehicle' => 'boolean',
            'is_goods' => 'boolean',
            'show_on_website' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Types the website tools can price and place in a container.
     */
    public function scopeForWebsite(Builder $query): void
    {
        $query->where('show_on_website', true)
            ->where('is_goods', true)
            ->whereNotNull('length_in')
            ->whereNotNull('width_in')
            ->whereNotNull('height_in')
            ->orderBy('sort')
            ->orderBy('name');
    }

    public function cubicFeet(): float
    {
        return round($this->length_in * $this->width_in * $this->height_in / self::CUBIC_INCHES_PER_CUBIC_FOOT, 3);
    }
}
