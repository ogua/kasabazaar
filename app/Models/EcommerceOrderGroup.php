<?php

namespace App\Models;

use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class EcommerceOrderGroup extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected static string $auditLog = 'marketplace';

    protected $table = 'ecommerce_order_groups';

    /** @var list<string> */
    protected static array $auditRedacted = ['guest_access_token', 'guest_cart_key'];

    /** @var list<string> */
    protected $hidden = ['guest_access_token', 'guest_cart_key'];

    protected function casts(): array
    {
        return [
            'payment_status' => EcommerceOrderPaymentStatus::class,
            'subtotal_ghs' => 'decimal:2',
            'shipping_fee_ghs' => 'decimal:2',
            'discount_ghs' => 'decimal:2',
            'tax_ghs' => 'decimal:2',
            'total_ghs' => 'decimal:2',
            'total_usd' => 'decimal:2',
            'exchange_rate' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $group) {
            if (empty($group->order_group_number)) {
                $group->order_group_number = self::generateOrderGroupNumber();
            }
        });
    }

    public static function generateOrderGroupNumber(): string
    {
        $prefix = 'KMB-GRP-'.now()->format('Ymd').'-';

        // The highest number used, not a count: a count falls behind for the rest of the day
        // once one of today's orders is permanently deleted, and every checkout then clashes.
        $last = self::withTrashed()
            ->where('order_group_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(order_group_number) DESC')
            ->orderByDesc('order_group_number')
            ->value('order_group_number');

        return $prefix.sprintf('%04d', (int) Str::afterLast((string) $last, '-') + 1);
    }

    public function isGuest(): bool
    {
        return $this->guest_access_token !== null;
    }

    /**
     * Re-add the totals from the orders still standing, so a shopper is never asked to
     * pay for an order in the same purchase that was cancelled before payment.
     */
    public function recalculateTotals(): void
    {
        $orders = $this->orders()->where('status', '!=', EcommerceOrderStatus::Cancelled->value)->get();
        $total = round((float) $orders->sum('total_ghs'), 2);
        $rate = (float) $this->exchange_rate;

        $this->update([
            'subtotal_ghs' => $orders->sum('subtotal_ghs'),
            'shipping_fee_ghs' => $orders->sum('shipping_fee_ghs'),
            'tax_ghs' => $orders->sum('tax_ghs'),
            'discount_ghs' => $orders->sum('discount_ghs'),
            'total_ghs' => $total,
            'total_usd' => $rate > 0 ? round($total / $rate, 2) : null,
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class, 'order_group_id');
    }
}
