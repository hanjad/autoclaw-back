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

        // Existing pending orders already reduced products.stock. Lock the pending order rows
        // before calculating holds so a concurrent cancellation/payment cannot change an order
        // after it has been counted but before reserved_stock is installed.
        DB::transaction(function () {
            $pendingOrderIds = DB::table('orders')
                ->where('status', 'pending_payment')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($pendingOrderIds->isEmpty()) {
                return;
            }

            DB::table('order_items')
                ->whereIntegerInRaw('order_id', $pendingOrderIds->all())
                ->whereNotNull('product_id')
                ->select('product_id', DB::raw('SUM(quantity) as held'))
                ->groupBy('product_id')->get()->each(function ($row) {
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
