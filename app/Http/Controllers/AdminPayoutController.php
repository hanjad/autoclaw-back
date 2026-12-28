<?php

namespace App\Http\Controllers;

use App\Models\Payout;
use App\Models\Shop;
use App\Services\OrderMailer;
use App\Services\PayoutService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPayoutController extends Controller
{
    public function index()
    {
        $items = PayoutService::due()->with('order')->orderBy('id')->get()->groupBy('shop_id');
        $shops = Shop::withTrashed()->whereIn('id', $items->keys())->get()->keyBy('id');

        $due = $items->map(function ($lines, $shopId) use ($shops) {
            $shop = $shops[$shopId];

            return [
                'shop_id' => $shopId,
                'shop' => $shop->name,
                'status' => $shop->verification_status,
                'bank_name' => $shop->bank_name,
                'account_number' => $this->accountNumber($shop),
                'account_name' => $shop->bank_account_name ?: $shop->account_name,
                'items' => $lines->map(fn ($item) => [
                    'id' => $item->id,
                    'order_reference' => $item->order->reference,
                    'test' => $item->order->paystack_mode === 'test',
                    'product_name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total,
                ])->values(),
            ] + PayoutService::split((int) $lines->sum('line_total'));
        })->values();

        $history = Payout::with('shop')->latest('id')->limit(50)->get()->map(fn ($payout) => [
            'id' => $payout->id,
            'shop' => $payout->shop?->name,
            'amount' => $payout->amount,
            'commission' => $payout->commission,
            'reference' => $payout->reference,
            'created_at' => $payout->created_at,
        ]);

        return response()->json(['data' => $due, 'history' => $history]);
    }

    // Records a transfer the admin has already made. No money moves here.
    public function store(Request $request)
    {
        $data = $request->validate([
            'shop_id' => 'required|integer',
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer|distinct',
            'amount' => 'required|integer|min:0', // what the admin saw and sent
            'reference' => 'required|string|max:100',
        ]);

        $result = DB::transaction(function () use ($request, $data) {
            $items = PayoutService::due()
                ->where('shop_id', $data['shop_id'])
                ->whereIn('id', $data['item_ids'])
                ->lockForUpdate()
                ->get();
            $split = PayoutService::split((int) $items->sum('line_total'));

            if ($items->count() !== count($data['item_ids']) || $split['amount'] !== (int) $data['amount']) {
                return null;
            }

            $payout = Payout::create($split + [
                'shop_id' => $data['shop_id'],
                'reference' => $data['reference'],
                'recorded_by' => $request->user()->id,
            ]);
            $items->toQuery()->update(['payout_id' => $payout->id]);

            return [$payout, $items];
        });

        if (!$result) {
            return response()->json(['message' => 'The amount due has changed. Reload and check it again.'], 409);
        }

        OrderMailer::paidOut(...$result);

        return response()->json(['data' => ['id' => $result[0]->id]], 201);
    }

    // Encrypted with APP_KEY, so a server with a different key cannot read it
    private function accountNumber(Shop $shop): ?string
    {
        try {
            return $shop->account_number;
        } catch (DecryptException $e) {
            report($e);

            return null;
        }
    }
}
