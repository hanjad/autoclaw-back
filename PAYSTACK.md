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

       PAYSTACK_TEST_SECRET_KEY=sk_test_xxxxxxxx
       PAYSTACK_CHECKOUT_ENABLED=true
       PAYSTACK_ACTIVE_MODE=test
       FRONTEND_URL=https://your-real-site.vercel.app

   Buyers return to the URL configured by `FRONTEND_URL` after payment.

   If Paystack shows a separate test webhook signing secret, set `PAYSTACK_TEST_WEBHOOK_SECRET`.
4. Set the **Test Webhook URL** to `https://autoclaw-q1jv.onrender.com/api/webhooks/paystack` and save.
5. Run `php artisan migrate` (Render runs it for you on every start). Configure the Laravel scheduler on the server; it runs expiry cleanup and interrupted initialization reconciliation every minute.

### Deploying the order migrations to an existing checkout database

If the database already contains orders from the earlier checkout implementation, use this sequence:

1. Keep the Paystack keys for any legacy modes configured. The migration leaves `paystack_mode` null on legacy orders because it cannot discover which Paystack account created an individual reference. Buyers will receive an operator-reconciliation response when trying to verify one of these orders; reconcile it against the originating Paystack account and record the verified outcome before relying on automated verification. New orders save their mode at checkout.
2. Stop or scale to zero every old API/web process and every scheduler/worker process that can create, cancel, expire, or process payments for orders. This includes webhook handling. Keep them stopped for the full migration; stopping only the scheduler does not prevent a buyer request or Paystack webhook from changing an order during the backfill.
3. Deploy the new code and let Render run migrations while those old writers remain stopped. Do not enable the new API or scheduler until migration completion.
4. Confirm both new order migrations show as **Ran**, then start the new API and scheduler/workers and enable checkout.

If order tables have never been deployed and there is no order ledger yet, there are no legacy orders to drain and this maintenance sequence is unnecessary.

## Try it
Register a buyer, put another seller's product in the cart, press Checkout, fill in the delivery details and pay with Paystack's test card
(at the time of writing `4084 0840 8408 4081`, any future expiry, CVV `408`; check Paystack's "test cards" page for the current ones).
You should land on "Payment received", the order shows as **Paid** under My orders, and the seller sees it under Orders with the delivery address.
Closing the Paystack page without paying leaves the order "Awaiting payment" with a Complete payment button until it expires.

## Going live
Paystack needs your business details verified before it gives you live keys. Keep the test credentials configured for existing test orders, add `PAYSTACK_LIVE_SECRET_KEY` (and `PAYSTACK_LIVE_WEBHOOK_SECRET` if separate), then set `PAYSTACK_ACTIVE_MODE=live`. Checkout remains disabled unless `PAYSTACK_CHECKOUT_ENABLED=true`. Keep both mode credentials available so old orders continue to verify with their recorded mode. Configure the **Live Webhook URL** separately and try a small real payment. Paystack charges a fee per transaction; check their pricing page.

## What it doesn't do yet
- **Sellers are not paid automatically.** Every payment lands in your Paystack balance. Paying sellers (Paystack transfers), ideally released
  after the buyer confirms delivery, is the next feature.
- No delivery fee, order emails, "mark as shipped", refunds screen or admin orders page yet.

## Troubleshooting
| Symptom | Cause |
|---|---|
| "Payments are not set up yet" (503) | Checkout is disabled or credentials for `PAYSTACK_ACTIVE_MODE` are missing |
| Payment setup is still being reconciled | Initialization may have reached Paystack without returning a saved URL; Check again or the scheduled reconciler will create a fresh payment reference and retry until the order expires |
| Paid on Paystack but the order stays unpaid | The webhook URL is wrong or the secret differs, and the buyer closed the page. Open the order page and press Check again, or fix the webhook |
| Buyer lands on the wrong site after paying | `FRONTEND_URL` isn't your real site |

## AWS S3 uploads
Product images and shop logos use `PUBLIC_DISK`; verification documents use `PRIVATE_DISK`. For S3, configure these backend environment values:

    PUBLIC_DISK=s3_public
    PRIVATE_DISK=s3_private
    AWS_ACCESS_KEY_ID=...
    AWS_SECRET_ACCESS_KEY=...
    AWS_DEFAULT_REGION=...
    AWS_PUBLIC_BUCKET=...
    AWS_PRIVATE_BUCKET=...
    AWS_PUBLIC_URL=https://... (optional CDN or bucket URL)

Set `AWS_PUBLIC_URL` to your CloudFront distribution domain when using CloudFront Origin Access Control (recommended), and keep S3 Block Public Access enabled. Set `AWS_PUBLIC_BUCKET` and `AWS_PRIVATE_BUCKET` explicitly to their respective buckets; the private disk requires a dedicated bucket and never falls back to `AWS_BUCKET`. If serving public objects directly from S3 instead, allow public `s3:GetObject` only for `product_images/*` and `shop_logos/*`; never grant public reads to the private bucket. Uploads do not set object ACLs, which works with S3 buckets that disable ACLs. S3 write failures throw and are logged instead of silently saving a missing file path. [AWS recommends keeping S3 Block Public Access enabled and using CloudFront OAC for public content](https://docs.aws.amazon.com/AmazonS3/latest/userguide/access-management.html).
