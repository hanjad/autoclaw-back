# Setting up email with Resend

## No domain? Use Brevo over port 2525 (no package, no DNS)

Resend (below) needs a domain whose DNS you can edit. If you don't have one yet, **Brevo** works without a domain: you verify a
single sender address by email. It uses plain SMTP on port **2525**. Render's free plan blocks ports 25, 465 and 587, but not 2525,
and Laravel already supports SMTP, so nothing has to be installed.

1. Sign up at brevo.com (the free plan allows 300 emails a day; check their pricing page).
2. **Senders, Add a sender**: name `Autoclaw`, and an email address you own, for example your Gmail. Brevo emails you a 6-digit
   code; enter it. Brevo will warn that your domain isn't authenticated. That is expected without a domain.
3. **SMTP & API, SMTP tab**: copy the **SMTP login** (it looks like `abc123@smtp-brevo.com`) and click **Generate a new SMTP key**.
   The key is your SMTP password. The login is not the sender address.
4. Set these in your local `.env`, then run `php artisan config:clear`:

       MAIL_MAILER=smtp
       MAIL_SCHEME=smtp
       MAIL_HOST=smtp-relay.brevo.com
       MAIL_PORT=2525
       MAIL_USERNAME=abc123@smtp-brevo.com
       MAIL_PASSWORD=your-smtp-key
       MAIL_FROM_ADDRESS="the-sender-you-verified@gmail.com"
       MAIL_FROM_NAME="Autoclaw"

5. Test: `php artisan mail:test you@gmail.com`. If your home network blocks port 2525, skip this and test on Render instead.
6. Put the same variables in Render's **Environment** tab (and set `FRONTEND_URL` to your real site). Saving redeploys.

What to expect:
- Mail "from" a Gmail address often lands in spam, because the sending server isn't the one Gmail's own records name. Fine for testing and a
  soft launch; not good enough for launch.
- New Brevo accounts are sometimes reviewed before sending is allowed. If you get an "SMTP account not activated" style error,
  Brevo's support has to switch it on.
- For launch, buy a domain you control, authenticate it in Brevo (or use Resend), and send from `no-reply@yourdomain`.

---

Render's free plan blocks SMTP, so the app sends mail through Resend's HTTPS API. Laravel already supports it.

Emails the app sends: the **verification code** (registration and resend), the **admin invite**, and the **shop review result**
(approved, declined or suspended) to the vendor. On Resend's free plan you can send **100 emails a day and 3,000 a month**,
with 1 verified domain, and sending pauses when you reach the limit. Check resend.com/pricing for current limits.

## A. Account and key
1. Sign up at resend.com.
2. **API Keys, Create API Key**, permission **Sending access** (limit it to your domain once it exists). The key starts with `re_`
   and is shown only once. Save it in a password manager.

## B. Verify your domain (needed to email real users)
1. **Domains, Add Domain**. Use a domain you control, e.g. `6bytes.site`, and pick the region closest to your app.
2. Resend shows DNS records. Add each one exactly as shown at the place that manages your DNS (your registrar or host):
   - a **DKIM** TXT record at `resend._domainkey`
   - an **MX** record and a **TXT (SPF)** record on the `send` subdomain
   These don't touch your normal mail records.
3. Click **Verify**. It can take minutes, and up to 72 hours. Wait for **Verified**.

Until the domain is verified you can still test: Resend lets you send from `onboarding@resend.dev`, but only to the email
address of your own Resend account.

## C. Install the package (once, on your computer)
In the backend folder:

    composer require resend/resend-php

Commit `composer.json` and `composer.lock` and push. Without the package the app errors as soon as it tries to send.

## D. Test on your computer
In your local `.env` (and `php artisan config:clear` after):

    MAIL_MAILER=resend
    RESEND_API_KEY=re_xxxxxxxxxxxx
    MAIL_FROM_ADDRESS="no-reply@6bytes.site"
    MAIL_FROM_NAME="Autoclaw"

Then:

    php artisan mail:test you@gmail.com

It prints which mailer it used. Check the inbox and the spam folder. Resend's dashboard, **Logs**, shows every attempt and why
one failed. When it works, put `MAIL_MAILER=log` back if you'd rather not send real email while developing.

## E. Turn it on in Render
In the service's **Environment** tab set:

    MAIL_MAILER=resend
    RESEND_API_KEY=re_xxxxxxxxxxxx
    MAIL_FROM_ADDRESS=no-reply@6bytes.site
    MAIL_FROM_NAME=Autoclaw
    FRONTEND_URL=https://your-real-site.com

`FRONTEND_URL` matters: the links in verification and review emails are built from it. With `http://localhost:5173` they
only work on your own computer. Saving redeploys the service. Test by registering a new user from the live site.

## F. If it doesn't work
| Symptom | Cause |
|---|---|
| Class `Resend` not found, or the transport is missing | Section C wasn't done, or `composer.lock` wasn't pushed |
| 401 or 403 from Resend | The API key is wrong, or limited to another domain |
| "The domain is not verified" | `MAIL_FROM_ADDRESS` is on a domain that isn't Verified yet (section B) |
| Email arrives in spam | The DKIM and SPF records aren't verified, or the From address is on a different domain |
| Nothing arrives and no error | Check Resend's Logs. On the free plan the daily limit of 100 may be reached |
| The link in the email opens localhost | `FRONTEND_URL` on Render isn't your real site |
| Registration is slow | Mail is sent while the request waits. A queue with a worker fixes this later |

## G. Later
Add a DMARC record for your domain, handle bounces with Resend's webhooks, and move sending to a queue once you run a worker.
