<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    protected $fillable = ['order_id', 'due_key', 'amount', 'paystack_reference', 'recorded_by'];

    protected $casts = ['amount' => 'integer'];
}
