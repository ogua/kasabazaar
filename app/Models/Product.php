<?php

namespace App\Models;

use App\Services\ProductTypeMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    use HasUuids;

    protected $fillable = [
        'branch_id',
        'name',
        'category',
        'weight',
        'value',
        'item_type_id',
        'length_in',
        'width_in',
        'height_in',
        'size_reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'length_in' => 'float',
            'width_in' => 'float',
            'height_in' => 'float',
            'size_reviewed_at' => 'datetime',
        ];
    }

    /**
     * Products are mostly typed in on the spot while booking, so give each one the item type
     * its name points to. Anything the name does not settle is left for staff.
     */
    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            if (blank($product->item_type_id)) {
                $product->item_type_id = ProductTypeMatcher::typeFor((string) $product->name)?->id;
            }
        });
    }

    public function itemType(): BelongsTo
    {
        return $this->belongsTo(ItemType::class);
    }

    /**
     * No item type, or no size from either the product or its type, and not yet looked at.
     */
    public function scopeNeedsSizeReview(Builder $query): void
    {
        $query->whereNull('size_reviewed_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('item_type_id')
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('length_in')
                    ->whereHas('itemType', fn (Builder $type) => $type->where('is_goods', true)->whereNull('length_in'))));
    }

    /**
     * Outer size in inches: the product's own when staff have measured it, otherwise its type's.
     *
     * @return array{length: float, width: float, height: float}|null
     */
    public function dimensions(): ?array
    {
        foreach ([$this, $this->itemType] as $source) {
            if ($source && $source->length_in > 0 && $source->width_in > 0 && $source->height_in > 0) {
                return ['length' => $source->length_in, 'width' => $source->width_in, 'height' => $source->height_in];
            }
        }

        return null;
    }
}
