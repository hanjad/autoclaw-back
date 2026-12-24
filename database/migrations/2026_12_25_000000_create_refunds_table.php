<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('due_key'); // what was refunded: "order", "item:5" or "payment:<reference>"
            $table->unsignedBigInteger('amount'); // naira
            $table->string('paystack_reference');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['order_id', 'due_key']); // the same money cannot be recorded twice
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
