<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment reminder sent (or being sent) to a shipment's sender.
 */
class PaymentReminder extends Model
{
    use Auditable, HasUuids;

    protected static string $auditLog = 'payments';

    protected function casts(): array
    {
        return [
            'balance_usd' => 'decimal:2',
            'sent_at' => 'datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * @return array{0: class-string, 1: mixed}|null
     */
    public function auditScope(): ?array
    {
        return [Shipment::class, $this->shipment_id];
    }
}
