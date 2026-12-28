<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payout extends Model
{
    protected $fillable = ['shop_id', 'gross', 'commission', 'amount', 'reference', 'recorded_by'];

    protected $casts = ['gross' => 'integer', 'commission' => 'integer', 'amount' => 'integer'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class)->withTrashed();
    }
}
