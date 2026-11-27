# Retapays checkout for growmediafans.com (approved by owner 2026-11-28)

## Why
The owner wants Retapays (hosted checkout, card and iDEAL, EUR) to **replace** the outside gateway at
hnh-media.com. The same owner already runs Retapays on genuinesocial.com (`D:\genuinesocials 28oct`,
`includes/RetapaysPayment.php`); this site should behave the same way.

It also closes a hole in today's checkout: `POST /api/checkout/confirm-payment` marks any pending order
paid with no check, and the amount sent to the gateway is computed in the browser. Anyone can get an
order fulfilled for free.

## Goals
- Every web checkout pays through Retapays. The order becomes paid **only** when Retapays reports the
  checkout `paid` and id, reference, amount and currency all match what we created.
- The amount charged is computed on the server from the order(s) in the database.
- The buyer lands on `/checkout/complete`, which waits for the real status and says paid / still
  waiting / not completed.
- Orders whose buyer closes the tab after paying still become paid without anyone doing anything.

## Non-goals
- No buyer choice of payment method, no admin on/off switch per method.
- No change to how paid orders reach the SMM provider: today a paid order goes to `processing` and an
  admin sends it (`Admin\OrderController` dispatches `ProcessOrderJob`). Keep exactly that.
- No refunds through Retapays (do them in the Retapays dashboard).
- No removal of the dead Stripe/Tap code in `PaymentService` beyond what is needed; leave it.

## Anti-goals (failure even if it "works")
- Any path that can mark an order paid without Retapays saying so.
- Charging a different amount than the order total converted at the rate stored with the checkout.
- Changing a cancelled, refunded or already-paid order because a late status came in.

## How Retapays works (from the genuinesocials integration)
- Auth: `Authorization: Bearer <checkout key>`; base `https://retapays.com`. Each website is added and
  verified in the Retapays dashboard (Integrations > Hosted Checkout API: publish a verification file,
  Verify) and gets its own key. growmediafans.com needs its own.
- `POST /api/v1/checkout` `{amount: "12.34", currency: "EUR", reference, return_url}` -> `201`
  `{id, status: "open", url, reference, amount, ...}`. Same site + reference + amount + currency is
  treated as the same checkout, so one retry with the same payload on timeout / 429 / 503 is safe.
- `GET /api/v1/checkout/{id}` -> `{id, status, reference, amount, currency, paid_at}`; status is one of
  `open`, `pending`, `paid`, `review`, `cancelled`, `expired`.
- **No webhook.** The shop must ask.
- EUR only. Amount is a string with two decimals.

## Approaches considered
1. **Port the genuinesocials logic into the Laravel API (chosen).** Server creates the checkout, stores
   it, redirects; status is pulled by the complete page and by a scheduled check. Same proven rules, one
   code path, closes the hole.
2. Keep the Next.js proxy route and call Retapays from Next. Rejected: the key would live in the web app,
   and the order/payment state lives in Laravel, so confirming would still need a trusted call back.
3. Ask Retapays for a webhook. Not available today; the design can add one later without changes to the
   rest.

For the background check (approach 1) the API on Railway runs only `php artisan serve`; no scheduler or
queue worker is running, so `routes/console.php` schedules never fire today. Chosen: a dedicated artisan
command `retapays:check`, run by a **separate Railway cron service** (same repo, root `/api`, cron
`*/5 * * * *`). Rejected: running `schedule:work` inside the web service (would also start the dormant
`SyncOrderStatusJob`, a behaviour change nobody asked for).

## Design
### Config
- Env (Railway, `youtubesmm` service and the cron service): `RETAPAYS_CHECKOUT_KEY`,
  `RETAPAYS_BASE_URL` (default `https://retapays.com`). In `config/services.php` under `retapays`.
- Setting `usd_eur_rate` (group `payment`), edited on the existing admin Settings page (payment tab).
  Replace the Stripe/Tap fields shown there with "USD to EUR rate".
- Retapays is "ready" when key is set and rate > 0. If not ready, `POST /payments/retapays/checkout`
  returns 503 "Payments are temporarily unavailable" and the checkout box shows that message. The order
  created just before stays `pending` (harmless, as today).

### Data
- Migration: add `retapays` to `payments.provider` enum.
- One `payments` row per checkout, attached to the order the browser sent (the primary order of a
  group): `provider=retapays`, `payment_intent_id` = Retapays checkout id, `amount` = EUR amount,
  `currency=EUR`, `status` mapped (open/pending -> `pending`, review -> `processing`, paid -> `completed`,
  cancelled/expired -> `failed`, mismatch -> `failed`), `metadata` = {retapays_status, rate, amount_usd,
  url, checked_at, paid_at, note}.
- Reference = `order_number` of the order the browser sent. A group is found by `group_id`, never by
  `order_number` (builder's call: `orders.order_number` is `unique` in the migrations while
  `CheckoutService` gives every order of a multi-link group the same number, so multi-link checkout
  may already fail on insert; that is a separate, pre-existing issue and not fixed here). Amount = sum
  of `amount` of all pending orders in the group (or the single order) x rate, rounded half-up to cents.

### API (Laravel)
- `RetapaysService`: `createCheckout(Order)`, `sync(Payment, minGapSeconds)`, `syncOpen()`; HTTP via
  Laravel `Http` client (timeout 20 s).
- `POST /api/payments/retapays/checkout` `{order_id}`: order must exist, be `pending` payment, and (if it
  has a user) belong to the caller. If an open checkout for the same order and same amount exists, return
  its url instead of creating another. Response `{url, amount_eur, amount_usd, rate}`.
- `GET /api/payments/retapays/status?order=<order_number>`: finds the Retapays payment by its
  reference (stored in metadata, or via the order with that number and its `payments` row), syncs it
  if checked more than 5 s ago, returns `{status: paid|waiting|review|failed}` only (no amounts, no
  email). Rate-limited (throttle 30/min per IP).
- Sync rules (same as genuinesocials):
  - `paid` + all four match -> payment `completed`; every order in the group that is still `pending`
    payment and status `pending` -> `payment_status=completed`, `status=processing`. Anything else is not
    touched; a note is logged.
  - `paid` but something differs -> payment `failed` with metadata `mismatch`, order untouched, error log.
  - `review` -> stays pending, note.
  - `cancelled` / `expired` -> payment `failed`; orders still pending -> `payment_status=failed`,
    `status=cancelled`.
  - `open` / `pending` -> no change.
- `php artisan retapays:check`: syncs Retapays payments in pending/processing created in the last 24 h
  (review: 7 days), at most 50 per run, skipping ones checked in the last 60 s.
- **Remove** `POST /api/checkout/confirm-payment` (route and method).

### Web (Next.js)
- `new-express-checkout.tsx` (live) and `express-checkout.tsx`: after `createOrder`, call
  `POST /payments/retapays/checkout` via `lib/api.ts`, then `window.location.href = url`. Return URL:
  `${SITE_URL}/checkout/complete?order=<order_number>`. Show "Charged in euros: about €X" under the
  total, computed from the rate exposed by a small public `GET /api/payments/retapays/info`
  `{ready, rate}`; if not ready, disable the pay button with the unavailable message.
- Delete `app/api/payment/checkout/route.ts` and `NEXT_PUBLIC_PAYMENT_GATEWAY_URL` use.
- `/checkout/complete`: read `order`; poll status every 5 s for up to 2 min. `paid` -> current success
  card. `waiting`/`review` -> "We're confirming your payment; this page updates by itself. You can also
  check the order later under My Orders." (Builder's call: the API sends no emails today, so the page
  promises none.) `failed` -> "Payment wasn't completed" with a link back to services.
  Remove the `confirmPayment` call.
- Wording: "Secure payment by card or iDEAL via Retapays" near the pay button.

### Retapays site verification
The owner gets a verification file from the Retapays dashboard; it is served from
`apps/web/public/<file name>` so `https://growmediafans.com/<file name>` returns it.

## Tests
PHPUnit feature tests in `api/tests/Feature` with `Http::fake()`: checkout creation (single + group,
amount, retry on 503, reuse of open checkout, not-ready 503, not-own-order 403, already-paid 400), every
sync status, amount/reference mismatch, late paid on cancelled order, status endpoint output, the
artisan command, and that `confirm-payment` is gone. SQLite in-memory.

## Rollout
1. Owner adds growmediafans.com in Retapays, verifies it, and sets `RETAPAYS_CHECKOUT_KEY`.
2. Set the rate in admin Settings.
3. Merge to `main` (auto-deploys api, web, admin). Create the Railway cron service for `retapays:check`.
4. Orders paid on hnh-media.com but not yet confirmed at deploy time will stay `pending`; the owner
   checks them by hand in the hnh-media dashboard.

## Left to the builder
File/class names, exact UI copy beyond the lines above, how the mismatch note is surfaced in admin
(log + payment metadata is enough).
