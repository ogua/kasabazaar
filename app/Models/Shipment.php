<?php

namespace App\Models;

use App\Enums\ShippingStatus;
use App\Enums\TaxTreatment;
use App\Models\Concerns\Auditable;
use App\Service\ExchangeRateService;
use App\Services\Audit\Audit;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\LateFeeService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Shipment extends Model
{
    use Auditable, HasUuids;

    protected static string $auditLog = 'shipments';

    /** @var list<string> */
    protected static array $auditExcept = ['total_ghs', 'revenue', 'revenue_ghs', 'tax_rates', 'import_tax_estimate_unbilled', 'container_number', 'client_sequence', 'total_shipment_sequence', 'msc_tracking_updated_at'];

    /** @var list<string> */
    protected static array $auditRedacted = ['public_view_token', 'external_token'];

    /** @var list<string> */
    protected static array $auditHighRisk = ['total', 'discount', 'insurance', 'import_tax', 'tax_treatment', 'late_fee', 'payment_due_at', 'exchange_rate_at_shipment', 'client_id', 'status', 'paid', 'payment_status'];

    protected $guarded = ['id'];

    /**
     * Set to true before saving to stop {@see \App\Observers\ShipmentObserver}
     * from firing client email/SMS lifecycle alerts for this save (e.g. a bulk
     * back-office correction). Not persisted.
     */
    public bool $suppressLifecycleAlerts = false;

    /**
     * Status history ({@see ShipmentUpdate}) is written by ShipmentObserver whenever
     * the status changes, so every path — admin, API, trips, bulk jobs — leaves a
     * trail on the public tracking page. Set these before saving to steer that row.
     * Not persisted.
     *
     * $statusHistoryNote:     ['location' => ..., 'remarks' => ...] for the automatic row.
     * $statusHistoryRecorded: true when the caller has already written its own row.
     */
    public ?array $statusHistoryNote = null;

    public bool $statusHistoryRecorded = false;

    protected $casts = [
        'status' => ShippingStatus::class,
        'insurance_accepted' => 'boolean',
        'external_form_completed' => 'boolean',
        'is_received' => 'boolean',
        'signed_received_form' => 'boolean',
        'is_disclaimer_agreed' => 'boolean',
        'is_agreement_agreed' => 'boolean',
        'exchange_rate_at_shipment' => 'decimal:4',
        'total' => 'decimal:2',
        'total_ghs' => 'decimal:2',
        'msc_tracking_updated_at' => 'datetime',
        'tax_treatment' => TaxTreatment::class,
        'import_tax_overridden' => 'boolean',
        'tax_rates' => 'array',
        'payment_due_at' => 'datetime',
        'late_fee_assessed_at' => 'datetime',
        'late_fee_waived_at' => 'datetime',
    ];

    // Automatically update related items after saving
    protected static function booted()
    {
        // Before creating, capture exchange rate
        static::creating(function ($shipping) {
            if (blank($shipping->public_view_token)) {
                $shipping->public_view_token = self::generatePublicViewToken();
            }

            if (! $shipping->exchange_rate_at_shipment) {
                try {
                    $exchangeService = app(ExchangeRateService::class);
                    $shipping->exchange_rate_at_shipment = $exchangeService->getCurrentRate('USD', 'GHS');
                } catch (\Exception $e) {
                    $shipping->exchange_rate_at_shipment = 12.0; // Fallback
                }
            }

            // Calculate GHS equivalent
            if ($shipping->total && $shipping->exchange_rate_at_shipment) {
                $shipping->total_ghs = $shipping->total * $shipping->exchange_rate_at_shipment;
            }
        });

        // Before saving, sync the DB fields from the shipping_reference
        static::saving(function ($shipping) {
            if ($shipping->shipping_reference) {
                $parsed = self::parseShippingReference($shipping->shipping_reference);
                if ($parsed) {
                    $shipping->container_number = $parsed['container_number'];
                    $shipping->client_sequence = $parsed['container_seq_year'];
                    $shipping->total_shipment_sequence = $parsed['client_seq'];
                }
            }

            // The time to pay starts when there is a bill to pay: many shipments are booked at $0.
            if (blank($shipping->payment_due_at) && $shipping->total > 0 && (! $shipping->exists || $shipping->isDirty('total'))) {
                $shipping->payment_due_at = LateFeeService::dueDateFor($shipping);
            }

            // Recalculate GHS if total changes
            if ($shipping->isDirty('total') && $shipping->exchange_rate_at_shipment) {
                $shipping->total_ghs = $shipping->total * $shipping->exchange_rate_at_shipment;
            }
        });

        static::saved(function ($shipping) {
            $shipping->updateItemsShipmentId();
        });
    }

    /**
     * The "Shipping From (State)" / "To" choices: every place in config('website.service_states')
     * plus "Others". The stored value is the place name itself.
     *
     * @return array<string, string>
     */
    public static function routePlaceOptions(): array
    {
        $places = array_keys(config('website.service_states', []));

        return array_combine([...$places, 'Others'], [...$places, 'Others']);
    }

    /**
     * Parse shipping reference to extract components
     * Format: CON{N}-{YY}-C{CY}-{CS}
     *
     * @param  string  $reference  The shipping reference string
     * @return array|null Array with container_number, year, container_seq_year, client_seq or null if invalid
     */
    public static function parseShippingReference(string $reference): ?array
    {
        // Pattern: CON49-25-C40-020 or CON49-25-C40-20
        if (preg_match('/^CON(\d+)-(\d{2})-C(\d+)-(\d+)$/', $reference, $matches)) {
            return [
                'container_number' => (int) $matches[1],
                'year' => $matches[2],
                'container_seq_year' => (int) $matches[3],
                'client_seq' => (int) $matches[4],
            ];
        }

        return null;
    }

    /**
     * Generate shipping reference in format: CON(CN)-(Y)-C(CY)-(CS)
     * CN = Container Number (global, increments for new shipments, stays same for existing)
     * Y = 2-digit Year (from shipment date)
     * CY = Container sequence for the year (starts at 1 each year, increments for new containers)
     * CS = Client sequence within that container (number of clients shipped in this container)
     *
     * Example: CON50-26-C1-1 means:
     * - Container number 50
     * - Year 2026
     * - First container of 2026
     * - First client in this container
     *
     * @param  string  $shipmentType  'new' or 'existing'
     * @param  string|null  $shipmentDate  The shipment date to use for year calculation
     * @param  string|null  $excludeShipmentId  Exclude this shipment from counts (for edits)
     * @param  string|null  $existingShipmentId  The existing shipment to use for container reference
     */
    public static function generateShippingReference(
        string $shipmentType = 'new',
        ?string $shipmentDate = null,
        ?string $excludeShipmentId = null,
        ?string $existingShipmentId = null
    ): array {
        // Use provided shipment date or current date
        $date = $shipmentDate ? \Carbon\Carbon::parse($shipmentDate) : now();
        $currentYear = $date->format('Y');
        $yearShort = $date->format('y');

        // Get the latest shipping reference to parse actual values
        // This is more reliable than using DB fields which may have old/incorrect data
        $latestShipmentQuery = self::whereNotNull('shipping_reference')
            ->where('shipping_reference', 'like', 'CON%');

        if ($excludeShipmentId) {
            $latestShipmentQuery->where('id', '!=', $excludeShipmentId);
        }

        // Find the highest container number by parsing all references
        $allReferences = $latestShipmentQuery->pluck('shipping_reference')->toArray();

        $maxContainerNumber = 0;
        $maxContainerSeqThisYear = 0;

        foreach ($allReferences as $ref) {
            $parsed = self::parseShippingReference($ref);
            if ($parsed) {
                // Track highest global container number
                if ($parsed['container_number'] > $maxContainerNumber) {
                    $maxContainerNumber = $parsed['container_number'];
                }
                // Track highest container sequence for THIS year
                if ($parsed['year'] === $yearShort && $parsed['container_seq_year'] > $maxContainerSeqThisYear) {
                    $maxContainerSeqThisYear = $parsed['container_seq_year'];
                }
            }
        }

        if ($shipmentType === 'existing' && $existingShipmentId) {
            // Use the existing shipment's container details
            $existingShipment = self::find($existingShipmentId);

            if ($existingShipment && $existingShipment->shipping_reference) {
                $parsed = self::parseShippingReference($existingShipment->shipping_reference);

                if ($parsed) {
                    $containerNumber = $parsed['container_number'];
                    $containerSeqThisYear = $parsed['container_seq_year'];

                    // Count how many shipments exist with the same container number and year
                    $sameContainerRefs = array_filter($allReferences, function ($ref) use ($containerNumber, $yearShort) {
                        $p = self::parseShippingReference($ref);

                        return $p && $p['container_number'] === $containerNumber && $p['year'] === $yearShort;
                    });

                    // Find the max client sequence in this container
                    $maxClientSeq = 0;
                    foreach ($sameContainerRefs as $ref) {
                        $p = self::parseShippingReference($ref);
                        if ($p && $p['client_seq'] > $maxClientSeq) {
                            $maxClientSeq = $p['client_seq'];
                        }
                    }

                    $shipmentSequence = $maxClientSeq + 1;
                } else {
                    // Fallback if parsing fails
                    $containerNumber = $maxContainerNumber > 0 ? $maxContainerNumber : 1;
                    $containerSeqThisYear = $maxContainerSeqThisYear > 0 ? $maxContainerSeqThisYear : 1;
                    $shipmentSequence = 1;
                }
            } else {
                // Fallback if existing shipment not found
                $containerNumber = $maxContainerNumber > 0 ? $maxContainerNumber : 1;
                $containerSeqThisYear = $maxContainerSeqThisYear > 0 ? $maxContainerSeqThisYear : 1;
                $shipmentSequence = 1;
            }
        } else {
            // New shipment = new container
            $containerNumber = $maxContainerNumber + 1;
            $containerSeqThisYear = $maxContainerSeqThisYear + 1;
            $shipmentSequence = 1; // First client in new container
        }

        // Format: CON(CN)-(Y)-C(CY)-(CS) e.g. CON50-26-C41-001
        $reference = sprintf(
            'CON%d-%s-C%d-%03d',
            $containerNumber,
            $yearShort,
            $containerSeqThisYear,
            $shipmentSequence
        );

        return [
            'reference' => $reference,
            'container_number' => $containerNumber,
            'client_sequence' => $containerSeqThisYear, // Container sequence for the year
            'total_shipment_sequence' => $shipmentSequence, // Client sequence in container
        ];
    }

    public const TRACKING_PREFIX = 'KRL';

    /**
     * Generate unique tracking number in format KRL + 7-digit zero-padded number.
     * e.g. KRL0047823. Numbers issued before the KASAROSE rebrand start with KBZ and still
     * resolve everywhere a tracking number is looked up.
     */
    public static function generateTrackingNumber(): string
    {
        do {
            $number = self::TRACKING_PREFIX.str_pad((string) mt_rand(0, 9_999_999), 7, '0', STR_PAD_LEFT);
        } while (self::where('tracking_number', $number)->exists());

        return $number;
    }

    /**
     * Public tracking page on kasarose.com, e.g. https://kasarose.com/tracking?ref=KRL2854072.
     * Falls back to the shipping reference, which the tracking page also accepts.
     */
    public function publicTrackingUrl(): ?string
    {
        $ref = $this->tracking_number ?: $this->shipping_reference;

        if (! $ref) {
            return null;
        }

        return config('group.parent.tracking_url').'?ref='.rawurlencode($ref);
    }

    /**
     * Generate unique external token for client self-service form
     */
    public static function generateExternalToken(): string
    {
        do {
            $token = Str::random(32);
        } while (self::where('external_token', $token)->exists());

        return $token;
    }

    /**
     * Generate unique token for the no-login public shipment activity page
     */
    public static function generatePublicViewToken(): string
    {
        do {
            $token = Str::random(32);
        } while (self::where('public_view_token', $token)->exists());

        return $token;
    }

    /**
     * Get previous receivers for a client (for auto-populate)
     */
    public static function getPreviousReceivers(string $clientId): \Illuminate\Database\Eloquent\Collection
    {
        return Receiver::whereHas('shipment', function ($query) use ($clientId) {
            $query->where('client_id', $clientId);
        })
            ->select('receiver_name', 'receiver_phone', 'receiver_email', 'country', 'state_region', 'city', 'address')
            ->distinct()
            ->get();
    }

    public function items()
    {
        return $this->hasMany(ShipmentItem::class, 'shipment_id');
    }

    public function puchaseditems()
    {
        return $this->hasMany(Purchaseditem::class, 'shipment_id');
    }

    public function pickupitems()
    {
        return $this->hasMany(PickupItems::class, 'shipment_id');
    }

    public function statusupdate()
    {
        return $this->hasMany(ShipmentUpdate::class, 'shipment_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'shipment_id');
    }

    public function paymentReminders(): HasMany
    {
        return $this->hasMany(PaymentReminder::class);
    }

    public function receivers()
    {
        return $this->hasMany(Receiver::class, 'shipment_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function originBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class, 'shipment_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function mcity(): BelongsTo
    {
        return $this->belongsTo(City::class, 'city');
    }

    public function mstate(): BelongsTo
    {
        return $this->belongsTo(State::class, 'state_region');
    }

    public function mcountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ShipmentMessage::class, 'shipment_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'shipment_id');
    }

    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class, 'shipment_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ShipmentMedia::class, 'shipment_id');
    }

    public function pickupSchedules(): HasMany
    {
        return $this->hasMany(PickupSchedule::class, 'shipment_id');
    }

    public function sourcePickup(): BelongsTo
    {
        return $this->belongsTo(PickupSchedule::class, 'pickup_schedule_id');
    }

    public function trips()
    {
        return $this->belongsToMany(Trip::class, 'trip_shipments')
            ->withPivot(['delivery_status', 'delivery_notes', 'delivered_at', 'receiver_signature'])
            ->withTimestamps();
    }

    /**
     * Get total expenses in USD for this shipment
     */
    public function getTotalExpensesUsdAttribute(): float
    {
        return $this->expenses()->sum('amount_usd');
    }

    /**
     * Get total expenses in GHS for this shipment
     */
    public function getTotalExpensesGhsAttribute(): float
    {
        return $this->expenses()->sum('amount_ghs');
    }

    /**
     * Get net profit (revenue - expenses) in USD
     */
    public function getNetProfitUsdAttribute(): float
    {
        return $this->revenue - $this->total_expenses_usd;
    }

    /**
     * What the company earns from this shipment in USD: the total less the import tax it only
     * collects for customs. A generated column of the same name exists so queries can sum it;
     * this keeps the figure right on a shipment changed since it was loaded.
     */
    public function getRevenueAttribute(mixed $stored): float
    {
        return array_key_exists('total', $this->attributes) && array_key_exists('import_tax', $this->attributes)
            ? round((float) $this->total - (float) $this->import_tax, 2)
            : (float) ($stored ?? $this->attributes['total'] ?? 0);
    }

    /**
     * Total amount paid against this shipment, in USD. `payments.amount` is
     * always the USD figure (see Payment::booted()).
     */
    public function getAmountPaidAttribute(): float
    {
        return (float) $this->payments()->sum('amount');
    }

    /**
     * Outstanding balance in USD, never negative.
     */
    public function getOutstandingBalanceAttribute(): float
    {
        return max(0, (float) $this->total - $this->amount_paid);
    }

    /**
     * The balance from the stored `paid` figure, for lists: no query per row.
     */
    public function balanceFromPaid(): float
    {
        return round(max((float) $this->total - (float) $this->paid, 0), 2);
    }

    /**
     * Whole days past the due date, zero or less when not overdue. Shipments from before due
     * dates existed are measured by the same payment terms, counted from their creation.
     */
    public function daysOverdue(): int
    {
        $dueAt = $this->payment_due_at ?? $this->created_at?->copy()->addDays(BillingSettings::lateFeeDays());

        return $dueAt ? (int) $dueAt->copy()->startOfDay()->diffInDays(now()->startOfDay(), false) : 0;
    }

    /**
     * Re-derive `paid` / `payment_status` from the payment rows and mirror the
     * result onto the invoice. Call this after recording or removing a payment.
     */
    public function recalculatePaymentStatus(): void
    {
        // Several screens hold a copy of the shipment loaded before the payment that brought
        // them here, and that payment can change the total by reducing a late fee.
        if ($this->exists && ! $this->isDirty('total')) {
            $this->setRawAttributes([
                ...$this->getAttributes(),
                ...(array) static::query()->toBase()->where('id', $this->getKey())->first(['total', 'total_ghs', 'late_fee', 'late_fee_percent', 'late_fee_assessed_at']),
            ]);
            $this->syncOriginalAttributes(['total', 'total_ghs', 'late_fee', 'late_fee_percent', 'late_fee_assessed_at']);
        }

        $paid = $this->amount_paid;

        $status = $paid <= 0
            ? 'pending'
            : ($paid >= (float) $this->total ? 'paid' : 'partial');

        $previousStatus = $this->getOriginal('payment_status');
        $previousPaid = $this->getOriginal('paid');

        $this->forceFill([
            'paid' => $paid,
            'payment_status' => $status,
        ])->saveQuietly();

        // Saved quietly so the status-change alerts don't fire; record it in the trail ourselves.
        if ($previousStatus !== $status || (float) $previousPaid !== (float) $paid) {
            Audit::event($this, 'payment_status_changed', "Shipment {$this->shipping_reference} payment status: {$previousStatus} → {$status} (paid {$paid})", [
                'old' => ['paid' => $previousPaid, 'payment_status' => $previousStatus],
                'attributes' => ['paid' => $paid, 'payment_status' => $status],
            ], $previousStatus === 'paid' && $status !== 'paid');
        }

        $this->invoice?->forceFill([
            'total_amount' => $this->total,
            'status' => match ($status) {
                'paid' => 'paid',
                'partial' => 'partial',
                default => 'unpaid',
            },
        ])->save();
    }

    /**
     * Public MSC "track a shipment" URL for this shipment's booking / BL number.
     */
    public function mscTrackingUrl(): ?string
    {
        if (blank($this->msc_tracking_number)) {
            return null;
        }

        return rtrim(config('services.msc.tracking_url'), '/')
            .'?agencyPath=msc&trackingNumber='.urlencode($this->msc_tracking_number);
    }

    /**
     * Scope for filtering by container number (e.g., CON51)
     */
    public function scopeByContainer($query, string $containerNumber)
    {
        return $query->where('shipping_reference', 'like', "{$containerNumber}-%");
    }

    /**
     * Scope for filtering by year
     */
    public function scopeByYear($query, int $year)
    {
        $yearSuffix = substr((string) $year, -2);

        return $query->where('shipping_reference', 'like', "%-{$yearSuffix}-%");
    }

    /**
     * Scope for filtering by container sequence (e.g., C2)
     */
    public function scopeByContainerSequence($query, int $year, int $sequence)
    {
        $yearSuffix = substr((string) $year, -2);
        $seqCode = "C{$sequence}";

        return $query->where('shipping_reference', 'like', "%-{$yearSuffix}-{$seqCode}-%");
    }

    /**
     * Get the container clearance record for this shipment's container.
     */
    public function containerStatus(): BelongsTo
    {
        return $this->belongsTo(ShipmentContainer::class, 'container_number', 'container_number');
    }

    /**
     * Full agent-delivery history for this shipment (separate from the fleet
     * Trip/TripShipment delivery system — see ShipmentDelivery for why).
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ShipmentDelivery::class);
    }

    /**
     * The most recent agent-recorded delivery, if any.
     */
    public function latestDelivery(): HasOne
    {
        return $this->hasOne(ShipmentDelivery::class)->latestOfMany('delivered_at');
    }

    // Custom method to update shipment_id for related items
    public function updateItemsShipmentId()
    {
        foreach ($this->receivers as $receiver) {
            foreach ($receiver->items as $item) {
                $item->update(['shipment_id' => $this->id]);
            }
        }
    }
}
