# Retapays Checkout Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the hnh-media.com gateway with Retapays hosted checkout, marking orders paid only when Retapays confirms a matching payment.

**Architecture:** A Laravel `RetapaysService` creates checkouts and pulls their status (Retapays has no webhook). Three public API endpoints serve the storefront; an artisan command run by a Railway cron service catches buyers who close the tab. The storefront redirects to Retapays and the complete page polls status. The unverified `confirm-payment` route is removed.

**Tech Stack:** Laravel 12 (PHP 8.3 on Railway, 8.4 locally), PHPUnit 11 with SQLite in-memory, `Http::fake()`; Next.js (apps/web, apps/admin), TypeScript, pnpm/turbo.

**Spec:** `docs/superpowers/specs/2026-11-27-retapays-checkout-design.md`

## Global Constraints
- Base URL env `RETAPAYS_BASE_URL`, default `https://retapays.com`; key env `RETAPAYS_CHECKOUT_KEY`, sent as `Authorization: Bearer <key>`. Config at `config('services.retapays.base_url')` / `config('services.retapays.key')`.
- Create: `POST /api/v1/checkout` body `{amount: "12.34", currency: "EUR", reference: <order_number>, return_url}`; success is HTTP 201 with `status: "open"`, an `https://` `url`, and `reference`/`amount` echoed exactly. One retry, same payload, after ~800 ms on connection error, 429 or 503.
- Read: `GET /api/v1/checkout/{id}`; statuses `open`, `pending`, `paid`, `review`, `cancelled`, `expired`.
- EUR amount = sum of USD `amount` of the group's still-pending orders × `usd_eur_rate`, rounded half-up to 2 decimals, formatted `"%.2f"` with `.`.
- Rate is Setting `usd_eur_rate` (group `payment`). Ready = key non-empty AND rate > 0.
- Orders table status spelling is **`canceled`** (one L). Payment status enum: `pending, processing, completed, failed, refunded`.
- Paid only if Retapays `status=paid` AND `id`, `reference`, `amount`, `currency=EUR` all equal what we stored. Only orders with `payment_status=pending` AND `status=pending` are ever changed.
- Paid orders → `payment_status=completed`, `status=processing`. Do NOT dispatch `ProcessOrderJob` (admin still sends orders).
- Buyer-facing status endpoint returns only `{status: paid|waiting|review|failed}`.
- Local PHP has no sqlite enabled: run tests with `php -d extension_dir=C:\php-8.4.5\ext -d extension=pdo_sqlite vendor/bin/phpunit` from `api/` (no global php.ini change).
- Commit after each task, messages ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus
1. Buyer pays, Retapays returns `paid` while our order was meanwhile `canceled` by admin → order must stay untouched, payment marked completed with a note in metadata (test in Task 2).
2. Buyer clicks Pay twice / reloads before redirect → second call reuses the open checkout instead of creating another (test in Task 1).
3. Rate changed in admin between two Pay clicks → a new checkout is created for the new amount; the status endpoint and sync use the newest Retapays payment for that reference (test in Task 1).
4. Status endpoint called with an unknown order number or an order without a Retapays payment → 404 with no detail, never a 500 (test in Task 3).
5. Retapays unreachable during sync → payment unchanged, `checked_at` updated, no exception escapes the command (test in Task 2).

---

### Task 1: Test harness, config, migration, checkout creation

**Files:**
- Create: `api/phpunit.xml` (Laravel default; env `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `APP_KEY=base64:` + 32 random bytes)
- Create: `api/tests/TestCase.php`, `api/tests/Feature/Retapays/RetapaysTestHelpers.php` (trait)
- Create: `api/database/migrations/2026_11_28_000010_add_retapays_to_payments_provider.php`
- Create: `api/app/Services/RetapaysService.php`, `api/app/Exceptions/RetapaysException.php`
- Modify: `api/config/services.php` (add `retapays` block), `api/.env.example` (add both env vars, remove nothing), `api/config/app.php` (add `'frontend_url' => env('FRONTEND_URL', 'http://localhost:4200')` — it does not exist today although Railway already sets `FRONTEND_URL`)
- Test: `api/tests/Feature/Retapays/CreateCheckoutTest.php`

**Interfaces:**
- Produces (trait `RetapaysTestHelpers`): `makeOrder(array $attrs = []): Order` (creates service+package as needed; defaults `amount=10.00`, `status=pending`, `payment_status=pending`, `guest_email=buyer@example.test`), `makeGroup(array $amounts): Collection<Order>` (same `group_id`, distinct order numbers), `setReady(float $rate = 0.92, string $key = 'rk_test')`, `fakeCreate(array $overrides = [], int $status = 201)`.
- Produces (`RetapaysService`):
  - `isReady(): bool`
  - `rate(): float`
  - `eurAmount(float $usd, float $rate): string`
  - `groupOrders(Order $order): \Illuminate\Support\Collection` — pending orders sharing `group_id`, or just `$order`
  - `createCheckout(Order $order, string $returnUrl): Payment` — throws `RetapaysException` (not ready, Retapays error, bad reply)
- Payment row written: `provider=retapays`, `reference=order_number`, `payment_intent_id=<checkout id>`, `amount=<eur>`, `currency=EUR`, `status=pending`, `metadata={retapays_status:'open', rate, amount_usd, url, checked_at:null, paid_at:null}`.

- [ ] **Step 1: `cd api && composer install`** then add `phpunit.xml`, `TestCase.php`, the trait.
- [ ] **Step 2: Write failing tests in `CreateCheckoutTest`** (use `RefreshDatabase`):
  - `test_creates_checkout_with_server_amount`: rate 0.92, order amount 10.00 → request sent with `amount "9.20"`, `currency "EUR"`, `reference` = order number, bearer `rk_test`; returns Payment with `payment_intent_id 'chk_1'`, `amount 9.20`, metadata url `https://retapays.com/pay/chk_1`.
  - `test_group_amount_is_sum_of_pending_orders`: group 10.00 + 5.55 at rate 0.92 → `"14.31"`.
  - `test_rounds_half_up`: 1.25 × 0.5 = 0.625 → `"0.63"`.
  - `test_retries_once_on_503`: first fake 503, second 201 → 2 requests, payment created.
  - `test_reuses_open_checkout_for_same_amount`: call twice → 1 HTTP request, same payment id.
  - `test_new_checkout_when_rate_changed`: create at 0.92, set 0.95, create again → 2 requests, 2 payments, second amount `9.50`.
  - `test_not_ready_throws`: no key → `RetapaysException`, no HTTP.
  - `test_bad_reply_throws`: 201 but echoed amount `"9.21"` → exception, no payment row.
  - `test_provider_enum_accepts_retapays` (covered implicitly by the above; ensures migration runs on SQLite).
- [ ] **Step 3: Run** `php -d extension_dir=C:\php-8.4.5\ext -d extension=pdo_sqlite vendor/bin/phpunit --filter CreateCheckoutTest` → FAIL (class missing).
- [ ] **Step 4: Implement** migration (`$table->enum('provider', ['stripe','tap','knet','retapays'])->default('stripe')->change();`, down restores the 3 values), config, exception, service. Reuse rule: newest `retapays` payment for the order with `status=pending`, `metadata.retapays_status=open`, same amount → return it.
- [ ] **Step 5: Run tests** → PASS.
- [ ] **Step 6: Commit** `feat(api): Retapays checkout creation`.

### Task 2: Status sync and scheduled check command

**Files:**
- Modify: `api/app/Services/RetapaysService.php`
- Create: `api/app/Console/Commands/RetapaysCheck.php` (signature `retapays:check {--limit=50}`)
- Test: `api/tests/Feature/Retapays/SyncTest.php`, `api/tests/Feature/Retapays/CheckCommandTest.php`

**Interfaces:**
- Consumes: Task 1 service + helpers.
- Produces:
  - `sync(Payment $payment, int $minGapSeconds = 0): string` — returns resulting Retapays status, or `'mismatch'`; never throws on HTTP failure.
  - `syncOpen(int $limit = 50): array` — `[status => count]`; picks `provider=retapays`, `status` in (`pending`,`processing`), created ≤ 24 h ago (≤ 7 days if `metadata.retapays_status=review`), oldest first, skipping ones checked < 60 s ago.
  - `buyerStatus(Payment $payment): string` — `completed`→`paid`; `processing`→`review`; `failed`→`failed`; else `waiting`.
- Status mapping (payment.status / orders): open,pending → `pending` / none; review → `processing` / none; paid+match → `completed` / group pending orders → `completed`+`processing`; paid+mismatch → `failed`, metadata `retapays_status=mismatch` + note / none; cancelled,expired → `failed` / group pending orders → `payment_status=failed`, `status=canceled`. Always write `metadata.checked_at`; set `metadata.paid_at` from Retapays `paid_at`.

- [ ] **Step 1: Write failing tests** (`Http::fake` the GET):
  - `test_paid_marks_group_processing` (both group orders → `completed`/`processing`; `ProcessOrderJob` not pushed — `Queue::fake()` + `assertNothingPushed`).
  - `test_paid_with_amount_mismatch_does_not_mark_paid` (amount `"9.21"` → returns `mismatch`, order still `pending`).
  - `test_paid_with_reference_mismatch_does_not_mark_paid`.
  - `test_late_paid_does_not_touch_canceled_order` (order `status=canceled` beforehand → stays `canceled`; payment `completed`; metadata `note` non-empty).
  - `test_review_keeps_order_pending` (payment `processing`, `buyerStatus` = `review`).
  - `test_cancelled_and_expired_cancel_pending_orders` (data provider for both).
  - `test_open_changes_nothing`.
  - `test_http_failure_leaves_payment_unchanged` (fake 500 and `ConnectionException`; returns previous status, `checked_at` set).
  - `test_min_gap_skips_recent_check` (checked 2 s ago, gap 5 → 0 HTTP requests).
  - `CheckCommandTest::test_command_syncs_open_payments_only` (one open 1 h old → synced; one 2 days old → skipped; one review 3 days old → synced; one completed → skipped); exit code 0; output contains counts.
- [ ] **Step 2: Run** `--filter "SyncTest|CheckCommandTest"` → FAIL.
- [ ] **Step 3: Implement** `sync`, `syncOpen`, `buyerStatus`, command. Order updates use a single conditional `UPDATE ... WHERE payment_status='pending' AND status='pending'` on the group ids (no read-modify-write).
- [ ] **Step 4: Run** → PASS; run full suite → PASS.
- [ ] **Step 5: Commit** `feat(api): Retapays status sync and retapays:check command`.

### Task 3: Public endpoints, rate setting, remove confirm-payment

**Files:**
- Create: `api/app/Http/Controllers/Checkout/RetapaysController.php`
- Modify: `api/routes/api.php` (remove `confirm-payment`; add routes below), `api/app/Http/Controllers/Checkout/CheckoutController.php` (delete `confirmPayment`), `api/app/Http/Controllers/Admin/SettingController.php` (`KEY_GROUP_MAP['usd_eur_rate'] = 'payment'`)
- Test: `api/tests/Feature/Retapays/EndpointsTest.php`

**Interfaces:**
- Routes (inside `payments` prefix, guest allowed):
  - `POST retapays/checkout` (`throttle:checkout`) body `{order_id:int}` (any client return URL is ignored) → 201 `{url, amount_eur, amount_usd, rate}`. Return URL is built server-side: `config('app.frontend_url') . '/checkout/complete?order=' . urlencode(order_number)`.
  - `GET retapays/status?order=<order_number>` (`throttle:30,1`) → 200 `{status}`; syncs with `minGapSeconds=5`; 404 `{message:'Not found'}` when no Retapays payment has that reference.
  - `GET retapays/info` → 200 `{ready: bool, rate: float|null}` (rate null when not ready).
- Errors from checkout: not ready → 503 `Payments are temporarily unavailable`; order not pending → 400; order has a `user_id` different from caller → 403; Retapays failure → 502 `Could not start payment, please try again`.
- Uses the existing `successResponse` / `errorResponse` helpers from `Controller`.

- [ ] **Step 1: Write failing tests:**
  - `test_checkout_returns_url` / `_503_when_not_ready` / `_400_when_already_paid` / `_403_for_other_users_order` / `_502_on_retapays_error`.
  - `test_status_returns_only_status_field` (assert JSON exactly `{"status":"paid"}` within the `data` envelope used by `successResponse`).
  - `test_status_404_for_unknown_order` and `test_status_404_for_order_without_retapays_payment`.
  - `test_info_ready_and_not_ready`.
  - `test_confirm_payment_route_is_gone` (POST `/api/checkout/confirm-payment` → 404 or 405, order unchanged).
  - `test_admin_can_save_rate` (admin user via Sanctum `actingAs`, `PUT`/`POST` to the existing settings update route with `{settings:{usd_eur_rate:0.92}}` → `Setting::get('usd_eur_rate') == 0.92`, group `payment`). Check the existing admin route path in `routes/api.php` before writing.
- [ ] **Step 2: Run** `--filter EndpointsTest` → FAIL.
- [ ] **Step 3: Implement** controller, routes, removals.
- [ ] **Step 4: Run** full suite → PASS. Also `php artisan route:list --path=payments` shows the 3 routes and no `confirm-payment`.
- [ ] **Step 5: Commit** `feat(api): Retapays endpoints; remove unverified confirm-payment`.

### Task 4: Storefront and admin

**Files:**
- Modify: `apps/web/src/lib/api.ts` (add `startRetapaysCheckout(orderId: number): Promise<{url: string; amount_eur: string; amount_usd: number; rate: number}>`, `getRetapaysStatus(orderNumber: string): Promise<{status: 'paid'|'waiting'|'review'|'failed'}>`, `getRetapaysInfo(): Promise<{ready: boolean; rate: number|null}>`; remove `confirmPayment`)
- Modify: `apps/web/src/components/checkout/new-express-checkout.tsx`, `apps/web/src/components/checkout/express-checkout.tsx`
- Delete: `apps/web/src/app/api/payment/checkout/route.ts`; remove `NEXT_PUBLIC_PAYMENT_GATEWAY_URL` from `apps/web/.env.example`, `apps/web/Dockerfile`, `apps/web/src/config/index.ts` if referenced there
- Modify: `apps/web/src/app/checkout/complete/page.tsx` (param `order`), `checkout-complete-client.tsx`
- Modify: `apps/admin/src/app/(dashboard)/dashboard/settings/page.tsx` (payment tab: replace Stripe and Tap cards with one "Retapays" card holding a number input `usd_eur_rate`, step 0.0001, min 0, help text "Euros charged per 1 USD. The Retapays key is set in Railway (RETAPAYS_CHECKOUT_KEY)."; update the settings type/defaults)

- [ ] **Step 1: Checkout components:** on mount call `getRetapaysInfo()`. If not ready: disable the pay button and show "Payments are temporarily unavailable. Please try again later." Otherwise under the total show `Charged in euros: about €{(total*rate).toFixed(2)}` and near the button "Secure payment by card or iDEAL via Retapays". On pay: `createOrder` → `startRetapaysCheckout(order_id)` → `window.location.href = url`; on error show the API message.
- [ ] **Step 2: Complete page:** read `order`; if missing show the existing generic card. Poll `getRetapaysStatus` immediately then every 5 s, stop at `paid`/`failed` or after 2 min. Copy: paid → current "Order Confirmed!" card (drop the "We've sent a confirmation email" line); waiting/review → title "Confirming your payment…", text "We're confirming your payment; this page updates by itself. You can also check the order later under My Orders."; failed → title "Payment wasn't completed", text "No payment was taken for this order.", button "Back to services" → `/services`; after 2 min still waiting → keep the waiting text and stop polling.
- [ ] **Step 3: Admin settings** as listed.
- [ ] **Step 4: Verify:** `pnpm install` at repo root, then `pnpm --filter @aynyoutube/web exec tsc --noEmit`, `pnpm --filter @aynyoutube/admin exec tsc --noEmit`, `pnpm --filter @aynyoutube/web build`, `pnpm --filter @aynyoutube/admin build` → all succeed; `rg -n "hnh-media|confirmPayment|PAYMENT_GATEWAY" apps` → no matches.
- [ ] **Step 5: Commit** `feat(web,admin): Retapays checkout flow and rate setting`.

### Task 5: Deployment notes

**Files:**
- Modify: `docs/deployment.md` (new "Retapays" section), `README.md` (payment line)

- [ ] **Step 1:** Document: env vars on the `youtubesmm` service; Railway cron service "retapays-check" (repo `yusufyal/youtubesmm`, root `/api`, same build, start command `php artisan retapays:check`, cron `*/5 * * * *`, shares DB env vars via references); verification file goes in `apps/web/public/`; set rate in admin; in-flight hnh-media orders are checked by hand.
- [ ] **Step 2: Commit** `docs: Retapays deployment`.
