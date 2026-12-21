<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'previous_references')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->json('previous_references')->nullable();
            });
        }
        if (!Schema::hasColumn('orders', 'paid_reference')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('paid_reference')->nullable();
            });
        }
        if (!Schema::hasColumn('orders', 'duplicate_payment_references')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->json('duplicate_payment_references')->nullable();
            });
        }

        // Existing rows predate mode tracking. The current active mode cannot prove which
        // Paystack account originated a legacy reference, so keep it null for explicit
        // reconciliation rather than permanently assigning potentially incorrect credentials.
    }

    public function down(): void
    {
        throw new \LogicException('Payment reference history is part of the order ledger and cannot be rolled back. Deploy a forward migration instead.');
    }
};
