<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();   // also the Paystack transaction reference
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            // pending_payment | paid | cancelled | needs_refund (paid, but the items sold out meanwhile)
            $table->string('status', 20)->default('pending_payment')->index();
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('total');
            $table->string('currency', 3)->default('NGN');

            $table->string('shipping_name');
            $table->string('shipping_phone', 20);
            $table->string('shipping_address');
            $table->string('shipping_city', 100);
            $table->string('shipping_state', 100);
            $table->text('notes')->nullable();

            $table->text('payment_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->restrictOnDelete();

            // What the buyer saw at the time of purchase, kept even if the product changes later
            $table->string('product_name');
            $table->string('brand')->nullable();
            $table->unsignedBigInteger('unit_price');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('line_total');

            $table->string('fulfillment_status', 20)->default('pending'); // pending | shipped | delivered
            $table->timestamps();

            $table->index(['shop_id', 'fulfillment_status']);
        });
    }

    public function down(): void
    {
        throw new \LogicException('Order tables are a payment ledger and cannot be rolled back. Deploy a forward migration instead.');
    }
};
