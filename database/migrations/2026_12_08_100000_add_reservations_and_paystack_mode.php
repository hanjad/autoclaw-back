<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (!Schema::hasColumn('products', 'reserved_stock')) {
            Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('reserved_stock')->default(0));
        }
        if (!Schema::hasColumn('orders', 'paystack_mode')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('paystack_mode', 10)->nullable());
        }
        if (!Schema::hasColumn('orders', 'initialization_attempts')) {
            Schema::table('orders', fn (Blueprint $table) => $table->unsignedTinyInteger('initialization_attempts')->default(0));
        }
        Schema::table('orders', function (Blueprint $table) { $table->unsignedBigInteger('subtotal')->change(); $table->unsignedBigInteger('total')->change(); });
        Schema::table('order_items', function (Blueprint $table) { $table->unsignedBigInteger('unit_price')->change(); $table->unsignedBigInteger('line_total')->change(); });

        // Existing pending orders already reduced products.stock. Represent those holds without subtracting stock again.
        DB::transaction(function () {
            DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.status', 'pending_payment')->whereNotNull('order_items.product_id')
                ->select('order_items.product_id', DB::raw('SUM(order_items.quantity) as held'))
                ->groupBy('order_items.product_id')->get()->each(function ($row) {
                    $held = (int) $row->held;
                    DB::table('products')->where('id', $row->product_id)->where('reserved_stock', 0)
                        ->update(['stock' => DB::raw('stock + ' . $held), 'reserved_stock' => $held]);
            });
        });
    }
    public function down(): void {
        throw new \LogicException('Order ledger and reservation columns are forward-only and cannot be rolled back. Deploy a forward migration instead.');
    }
};
