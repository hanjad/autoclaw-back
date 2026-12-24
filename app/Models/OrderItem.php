<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    public const PENDING = 'pending';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';

    // Target state => the only state it can be reached from
    private const FROM = [
        self::SHIPPED => self::PENDING,
        self::CANCELLED => self::PENDING,
        self::DELIVERED => self::SHIPPED,
    ];

    protected $casts = [
        'unit_price' => 'integer',
        'quantity' => 'integer',
        'line_total' => 'integer',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /**
     * Move a line to its next state. The WHERE on the current state makes this safe when two
     * requests arrive together: only one of them changes the row. Returns false if not allowed.
     */
    public function moveTo(string $status, ?string $reason = null): bool
    {
        $changes = ['fulfillment_status' => $status, "{$status}_at" => now()];
        if ($status === self::CANCELLED) $changes['cancel_reason'] = $reason;

        $moved = static::whereKey($this->id)
            ->where('fulfillment_status', self::FROM[$status])
            ->update($changes) === 1;

        $this->refresh();

        return $moved;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class)->withTrashed();
    }
}
