<?php

namespace App\Models;

use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class EcommerceOrder extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected static string $auditLog = 'marketplace';

    /** @var list<string> */
    protected static array $auditHighRisk = ['status', 'payment_status', 'total_ghs', 'discount_ghs', 'delivery_fee_ghs', 'shipping_fee_ghs'];

    protected $table = 'ecommerce_orders';

    protected function casts(): array
    {
        return [
            'status' => EcommerceOrderStatus::class,
            'payment_status' => EcommerceOrderPaymentStatus::class,
            'subtotal_ghs' => 'decimal:2',
            'shipping_fee_ghs' => 'decimal:2',
            'discount_ghs' => 'decimal:2',
            'total_ghs' => 'decimal:2',
            'total_usd' => 'decimal:2',
            'exchange_rate' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $order) {
            if (empty($order->order_number)) {
                $order->order_number = self::generateOrderNumber();
            }
        });

        // Whoever cancels it (customer, staff panel, staff app, expiry), an order cancelled
        // before payment must stop counting towards what its purchase still owes.
        static::updated(function (self $order) {
            if (! $order->wasChanged('status') || $order->status !== EcommerceOrderStatus::Cancelled) {
                return;
            }

            $group = $order->orderGroup()->first();

            if ($group?->payment_status === EcommerceOrderPaymentStatus::Pending) {
                $group->recalculateTotals();
            }
        });
    }

    public static function generateOrderNumber(): string
    {
        $prefix = 'KMB-'.now()->format('Ymd').'-';

        // The highest number used, not a count: a count falls behind for the rest of the day
        // once one of today's orders is permanently deleted, and every checkout then clashes.
        $last = self::withTrashed()
            ->where('order_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(order_number) DESC')
            ->orderByDesc('order_number')
            ->value('order_number');

        return $prefix.sprintf('%04d', (int) Str::afterLast((string) $last, '-') + 1);
    }

    public function scopeForCustomer(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Where the customer manages this order on the storefront: the private link for a
     * guest, the order page in their account for everyone else.
     */
    public function customerUrl(): string
    {
        $callback = parse_url((string) config('ecommerce.checkout_callback_urls.web'));
        $base = isset($callback['host'])
            ? ($callback['scheme'] ?? 'https').'://'.$callback['host'].(isset($callback['port']) ? ':'.$callback['port'] : '')
            : (string) config('app.frontend_url');

        $token = $this->orderGroup?->guest_access_token;

        return rtrim($base, '/').($token ? '/guest-order/'.$token : '/account/orders/'.$this->id);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function orderGroup(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrderGroup::class, 'order_group_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function pickupStation(): BelongsTo
    {
        return $this->belongsTo(PickupStation::class, 'pickup_station_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(PickupStation::class, 'warehouse_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(EcommerceReturn::class, 'order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EcommerceOrderItem::class, 'order_id');
    }

    public function deliveryDetail(): HasOne
    {
        return $this->hasOne(OrderDeliveryDetail::class, 'order_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(EcommerceOrderStatusHistory::class, 'order_id')->orderBy('created_at');
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(EcommerceOrderShipment::class, 'order_id');
    }

    public function rating(): HasOne
    {
        return $this->hasOne(EcommerceOrderRating::class, 'order_id');
    }
}
