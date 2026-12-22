<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\Order;
use App\Services\PaystackService;
use App\Exceptions\PaystackException;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduled with call(), not command(): a child process's output goes to /dev/null, which would hide logged errors.
Artisan::command('orders:release-expired', function () { $this->info('Released ' . Order::releaseExpired(250) . ' expired orders.'); })->purpose('Release expired checkout reservations');
Schedule::call(function () { Artisan::call('orders:release-expired'); })->name('orders:release-expired')->everyMinute()->withoutOverlapping(5);

Artisan::command('orders:reconcile-payments', function (PaystackService $paystack) {
    $eligibleOrders = Order::whereNotNull('paystack_mode')->whereHas('user')
        ->where('created_at', '<', now()->subMinutes(2))->with('user');
    $pendingOrders = (clone $eligibleOrders)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')
        ->where('expires_at', '>', now())->orderBy('initialization_attempts')->orderBy('id')->limit(10)->get();
    $paidOrders = (clone $eligibleOrders)->where('status', Order::PAID)->whereJsonLength('previous_references', '>', 0)
        ->inRandomOrder()->limit(10)->get();

    $pendingOrders->concat($paidOrders)->each(function (Order $order) use ($paystack) {
        if (!$order->paystack_mode || !$order->user) return;
        try {
            $result = null;
            $resultReference = null;
            $references = array_values(array_unique(array_merge($order->previous_references ?? [], [$order->reference])));
            foreach ($references as $reference) {
                $candidate = $paystack->findFor($reference, $order->paystack_mode);
                if (!$candidate) continue;
                $candidateStatus = $order->applyPayment($candidate);
                if ($candidateStatus === 'invalid') {
                    $order->increment('initialization_attempts');
                    return;
                }
                if ($candidateStatus === 'paid' || $candidateStatus === 'needs_refund') continue;
                if ($reference === $order->reference) {
                    $result = $candidate;
                    $resultReference = $reference;
                }
            }
            $order->refresh();
            if ($order->status !== Order::PENDING_PAYMENT) return;
            if ($result) {
                if ($resultReference !== $order->reference) return;
                if ($order->status !== Order::PENDING_PAYMENT || !$order->expires_at?->isFuture() || $order->payment_url) return;
                // The existing provider session has no URL stored for the buyer. Its reference
                // cannot safely be initialized again, so rotate to a new, unique reference.
                $retryReference = $order->renewPendingPaymentReference();
                if (!$retryReference) return;
                $payment = $paystack->initialize($order->user->email, $order->total * 100, $retryReference, rtrim((string) config('app.frontend_url'), '/') . '/checkout/complete', ['order_id' => $order->id, 'user_id' => $order->user_id], $order->paystack_mode);
                Order::whereKey($order->id)->where('reference', $retryReference)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->update(['payment_url' => $payment['authorization_url']]);
                return;
            }
            $order->refresh();
            if ($order->status !== Order::PENDING_PAYMENT || !$order->expires_at?->isFuture() || $order->payment_url) return;
            $initializationReference = $order->reference;
            $payment = $paystack->initialize($order->user->email, $order->total * 100, $initializationReference, rtrim((string) config('app.frontend_url'), '/') . '/checkout/complete', ['order_id' => $order->id, 'user_id' => $order->user_id], $order->paystack_mode);
            Order::whereKey($order->id)->where('reference', $initializationReference)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->update(['payment_url' => $payment['authorization_url']]);
        } catch (\Throwable $exception) {
            Order::whereKey($order->id)->where('status', Order::PENDING_PAYMENT)->whereNull('payment_url')->increment('initialization_attempts');
            report($exception);
        }
    });
})->purpose('Reconcile interrupted Paystack checkout initialization');
Schedule::call(function () { Artisan::call('orders:reconcile-payments'); })->name('orders:reconcile-payments')->everyMinute()->withoutOverlapping(15);
