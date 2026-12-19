# Taking payments with Paystack

## How a purchase works
1. The buyer checks out. The server rebuilds the order from the database (real prices, stock, no own products), **reserves the stock for 30 minutes**
   and asks Paystack for a payment page.
2. The buyer pays on **Paystack's own page**. Card details never touch your server.
3. Paystack sends the buyer back to `FRONTEND_URL/checkout/complete`, and also calls your **webhook**. Either path asks Paystack what
   really happened and marks the order paid only if the status is `success` and the amount and currency match. Doing it twice is harmless.
4. Unpaid orders release their stock after 30 minutes (`ORDER_PAYMENT_WINDOW_MINUTES`). If a payment arrives late, the stock is re-reserved,
   or the order is flagged **needs_refund** if it sold out meanwhile (refund it from the Paystack dashboard).

## Set it up (test mode first, no business verification needed)
1. Create an account at paystack.com and stay in **Test mode**.
2. **Settings, API Keys & Webhooks**: copy the **Secret key** (`sk_test_...`). You don't need the public key.
3. Backend settings, locally in `.env` and on Render under Environment:

       PAYSTACK_SECRET_KEY=sk_test_xxxxxxxx
       FRONTEND_URL=https://your-real-site.vercel.app     (buyers are sent back here)

   If the Paystack webhook page shows a separate signing secret, also set `PAYSTACK_WEBHOOK_SECRET`.
4. On the same Paystack page set the **Test Webhook URL** to `https://autoclaw-q1jv.onrender.com/api/webhooks/paystack` and save.
5. Create the new tables: `php artisan migrate` (Render runs it for you on every start).

## Try it
Register a buyer, put another seller's product in the cart, press Checkout, fill in the delivery details and pay with Paystack's test card
(at the time of writing `4084 0840 8408 4081`, any future expiry, CVV `408`; check Paystack's "test cards" page for the current ones).
You should land on "Payment received", the order shows as **Paid** under My orders, and the seller sees it under Orders with the delivery address.
Closing the Paystack page without paying leaves the order "Awaiting payment" with a Complete payment button until it expires.

## Going live
Paystack needs your business details verified before it gives you live keys. Then swap in `sk_live_...`, set the **Live Webhook URL**
(it is separate from the test one), and try a small real payment. Paystack charges a fee per transaction; check their pricing page.

## What it doesn't do yet
- **Sellers are not paid automatically.** Every payment lands in your Paystack balance. Paying sellers (Paystack transfers), ideally released
  after the buyer confirms delivery, is the next feature.
- No delivery fee, order emails, "mark as shipped", refunds screen or admin orders page yet.

## Troubleshooting
| Symptom | Cause |
|---|---|
| "Payments are not set up yet" (503) | `PAYSTACK_SECRET_KEY` is missing on the server |
| "We could not start the payment" (502) | Wrong or expired key, or Paystack is unreachable; see the Render log |
| Paid on Paystack but the order stays unpaid | The webhook URL is wrong or the secret differs, and the buyer closed the page. Open the order page and press Check again, or fix the webhook |
| Buyer lands on the wrong site after paying | `FRONTEND_URL` isn't your real site |
