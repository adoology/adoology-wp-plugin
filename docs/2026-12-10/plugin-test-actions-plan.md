# Plugin Test actions — Abandoned Cart Check + Checkout/Order Check

- **Source:** Notion "Adoology Plans & Task", page `432cc008-4b49-8161-975a-d1a4b20b0855`
- **Owner approved:** 2026-12-10
- **Status:** In Progress (Action 1 done; Action 2 blocked, waiting for an owner decision)
- **Branch:** `feature/plugin-test-actions`
- **Repo:** `adoology-wp-plugin` only (plugin side only)

> This file was reconstructed from the owner's task brief. The Notion page could not be read from the
> agent session, so the full spec and all rules below are copied from that brief.

## 0. AI agent rules R1–R14 (binding, no exceptions)

- **R1** Disconnect = plugin-side ONLY; never delete/remove the Adoology-side connection.
- **R2** Never click Disconnect while testing (it wipes the API key + webhook_secret).
- **R3** No connection-state changes without the owner (no Save Credentials / Connect / new API key). A connector "Test" action = test only.
- **R4** Never reveal or log full secrets — length + hash prefix only. Never type passwords.
- **R5** All-connections fire is FORBIDDEN (local DB is a production snapshot). Live pushes only to wp.test, single-connection.
- **R6** No fake success — a pass requires the real API response / delivery record / UI evidence.
- **R7** TEST marker is mandatory on all test/dummy data.
- **R8** Never merge PRs. One task = one branch = one PR.
- **R9** No deletes without the owner's explicit permission.
- **R10** The abandoned-cart 20-minute suppression is INTENTIONAL, not a bug — do not "fix" it.
- **R11** No forced min/max on minute settings — any value >= 0 is used exactly as given.
- **R12** Fresh-install abandoned tracking defaults ON; never change existing installs' saved choices.
- **R13** No release/publish without a full test; production upload is the owner's job. NO version bump in this task.
- **R14** The plugin rejects localhost/private API URLs — a safety rule, never bypass it (tests use the public HTTPS tunnel).

## 1. Preflight

- Start from `main` @ `55cf4b771db27deb597834bba9d4644959cce6af` with a clean working tree.
- Create the new branch `feature/plugin-test-actions` off `main`. Never commit on `main`. Never merge anything.
- The first commit is this plan document.

## 2. Feature: a "Test" page in the Adoology admin menu

There is a new **Test** page in the Adoology WP admin menu, beside **Logs**. It is a separate page, not a section on the Connection page.

### 2.1 Gating

- [x] The actions are visible and active ONLY when the store is connected.
- [x] Capability `manage_options` (WP admin only).
- [x] When the store is disconnected, the buttons are disabled and the page shows the reason.

### 2.2 Action 1: Abandoned Cart Check

- [x] Build a dummy abandoned-cart payload and send it through the EXACT SAME production code path as a real abandoned cart: same payload builder, same `ApiClient`, same endpoint.
- [x] NO shortcut or test-only path. If the real flow is broken, this test must fail too.
- [x] AUDIT FIRST: find the real abandoned-cart classes/methods (start in `src/IncompleteOrders.php` and `src/ApiClient.php`) and REUSE them. Report exactly which classes/methods were reused.

### 2.3 Action 2: Checkout/Order Check

- [ ] **BLOCKED (stop and report, see section 6.4):** same principle for the real order-created flow.
- [ ] Audit the real order sync path (look at `src/Events.php`, `src/OrderForm.php`, `src/ApiClient.php`), reuse its payload builder and endpoint, and report what was reused.

### 2.4 Dummy data

- [x] Customer name "TEST — Plugin Test".
- [x] A clearly fake TEST phone and TEST email that the real payload validators accept.
- [x] 1–2 dummy items, totals, a checkout/session id.
- [x] Only fields the real payload already has. NO invented fields.
- [x] A TEST marker in every place the real payload supports (name, note, identifier), so the records are findable and deletable in Adoology.
- [x] The payload goes ONLY to the Adoology API. No other real-world side effects.

### 2.5 Confirm step

- [x] A confirm step before each run, because a run creates real data in Adoology: a confirm dialog/screen that names what will be sent.
- [x] No run without confirm.

### 2.6 Result UI

- [x] Show the REAL API response: HTTP status plus response body / error summary.
- [x] An API error makes the test show FAILED with the real error. Never fake success.
- [x] The page shows each action's last-run time and last result.

### 2.7 Logging

- [x] Every run is written to the plugin Logs (use `src/Logger.php` / the existing Logs mechanism): action, time, payload summary, response.

### 2.8 Repeat runs

- [x] Follow the real flow's existing session/checkout binding and idempotency behaviour. Do not invent a parallel mechanism.
- [x] Document what happens on repeat runs.

### 2.9 Stop condition

**STOP AND REPORT, do not improvise,** if the real abandoned/order code paths cannot be reused without changing production behaviour.

## 3. Tests (all must pass)

Unit tests for:

- [x] (a) Gating: when not connected, the actions are disabled/blocked; a non-admin capability is blocked.
- [x] (b) Payload shape: the test payload matches the real builders' output shape (same keys/format).
- [x] (c) The TEST marker is present in the payload.
- [x] (d) No fake success: a simulated API error surfaces as a failed result that carries the real error.
- [x] (e) A run writes a Logs entry.

Gates: the full existing plugin test suite, Pint and PHPStan must be clean.

## 4. Out of scope

- Any backend (`adoology-app`) change. This task is plugin-side only.
- No backend `is_test` flag.
- No version bump, no release, no merge.
- Do NOT run the new Test buttons live on wp.test. wp.test browser acceptance is done by Muse/the owner after the PR exists.
- Do NOT click Disconnect (R2).

## 5. Deliverable

- The plan-doc commit first, then the implementation commits on `feature/plugin-test-actions`.
- ONE PR into `main`. Open it, NEVER merge it.
- The final summary lists: the reused classes/methods, the files changed, the test results, and the PR link.

## 6. Implementation notes (2026-12-10)

### 6.1 Audit: the real abandoned-cart path

1. `IncompleteOrders::capture()` (REST) → `store_snapshot()` stores the checkout row, with the customer encrypted under `adoology_checkout_{checkout_id}`, and queues `checkout.started` / `checkout.updated`.
2. `IncompleteOrders::advance_lifecycle()` (cron) marks rows idle longer than `adoology_incomplete_timeout_minutes` as `incomplete` and queues the abandoned-cart event `checkout.incomplete`. The payload is built by `incomplete_event_properties($row)`.
3. `Events::enqueue()` wraps the properties in the event envelope and stores it, encrypted, in the outbox table (the rows the Logs page lists).
4. `Events::process()` (cron/Action Scheduler) leases pending rows and posts them with `ApiClient::ingest_events()`, i.e. `ApiClient::request('POST', '/events')` → `POST {api}/v1/events`. It marks each row `sent`, or `retrying`/`failed` with `last_error`.

The abandoned-cart "20-minute suppression" (R10) is not in this plugin; it is on the Adoology side and was not touched.

### 6.2 What the Abandoned Cart Check reuses

- **`IncompleteOrders::enqueue_incomplete_event($row, $anonymous_id)`**: new. It is an extract-method refactor of the exact `checkout.incomplete` enqueue that `advance_lifecycle()` ran inline. The lifecycle now calls it, with no change in behaviour, and the test calls the same method.
- **`IncompleteOrders::incomplete_event_properties()`** (via the method above): the real payload builder.
- **`IncompleteOrders::to_minor()`**: the cart total.
- **`Crypto::encrypt()`**: the TEST customer is stored in the row exactly as `store_snapshot()` stores it (same context `adoology_checkout_{id}`), so the builder decrypts it the normal way.
- **`Events::enqueue()`**: envelope plus outbox row.
- **`Events::process()`**: the outbox worker itself, run in-request at most 3 passes until the TEST row leaves the queue.
- **`ApiClient::ingest_events()` / `ApiClient::request()`**: same client, same endpoint `POST /v1/events`, same auth, idempotency, URL safety (R14) and retries.
- **`Logger::log()`**: the run log.

The only parts not exercised are the browser capture and the idle timer. The TEST row is built in memory and never written to the checkout table, so the lifecycle never sends a second `checkout.incomplete` or a `checkout.expired` for it.

### 6.3 Behaviour

- **Gating:**
  - The **Test** page is under Adoology, after Logs, with capability `manage_options`.
  - Every run checks `TestActions::blocked_reason()`: admin capability, connected (`Connection::is_connected()`), API key saved, and abandoned-cart tracking on (real carts are not sent when it is off either).
  - When blocked, the checkbox and button are disabled and the page shows the reason.
- **Confirm:**
  - A required checkbox is checked server-side.
  - A JS confirm dialog names the TEST customer, phone and email.
  - The form is POST-only with a nonce. An unconfirmed submit sends nothing.
- **Dummy data:**
  - name `TEST — Plugin Test`
  - phone `+15555550100` (a fictional 555-01xx number)
  - email `plugin-test@example.com` (reserved domain)
  - address `TEST — Plugin Test — not a real order`, city `TEST`
  - Up to two of the store's own published simple products, quantity 1 each.
  - Fresh UUIDs for checkout, session and anonymous ids.
  - Only fields the real payload already has. The payload has no note field, so the marker is in name, address and city.
- **Result:**
  - **PASSED** only when the outbox row is `sent` and the captured HTTP status, when there is one, is 2xx.
  - **FAILED** on any API or transport error, showing the real HTTP status, response body (redacted, max 2000 chars) and the error.
  - **NOT CONFIRMED YET** when the row is still queued behind other events.
  - The last run (time, result, status, body, what was sent) is kept in the option `adoology_test_action_results` and shown on the page.
  - The HTTP status and body come from WordPress's `http_api_debug` action during the outbox pass.
- **Logs:**
  - Every run writes a `Plugin test "abandoned_cart": PASSED|FAILED|…` entry to the plugin log (WooCommerce logger, source `adoology-connector`) with the payload summary and the response.
  - The TEST event row also appears on the Adoology › Logs page.
- **Repeat runs:**
  - Each run is a new checkout with fresh ids, so each run creates one more TEST abandoned cart in Adoology. Delete them there by the TEST name.
  - Event ids are unique ULIDs, and the batch idempotency key is derived from them, as for real events.
  - Adoology's own suppression rules (R10) may hold back repeat runs.
- **Failed runs and retries:** a failed event stays in the outbox and is retried with backoff like any real event, so after a FAILED run the TEST cart may still arrive later.
- **Batching side effect:** running the worker in-request also delivers other pending events that are due. Those would have been sent by the scheduled worker within seconds anyway.

### 6.4 STOP AND REPORT: Action 2 (Checkout/Order Check) was not built

The plugin has no order-sync payload builder or order endpoint to reuse:

- Orders reach Adoology through **WooCommerce webhooks** that Adoology manages through the WooCommerce REST API. `Connection` only cleans them up locally.
- The only order-related events the plugin sends itself are:
  - `checkout.converted` / `checkout.recovered`, from `IncompleteOrders::mark_complete()`. That runs only for a real `WC_Order` and writes order meta.
  - `order.blocked`, from fraud blocking in `OrderForm::submit()`.
- Reusing the real order-created path would mean creating a real WooCommerce order. That has real-world side effects outside the Adoology API: the order record, stock, customer and admin emails, and webhook deliveries. The plan forbids this.
- Any alternative would be a test-only path or invented payload, which the plan also forbids.

Owner decision needed. For example:

- (a) Accept a real TEST WooCommerce order, created in a pending/unpaid status with emails suppressed, and let the WooCommerce webhook deliver it.
- (b) Test only the plugin's `checkout.converted` event against a real TEST order.
- (c) Drop Action 2.

### 6.5 Checks

- `vendor/bin/phpunit`: 256 tests OK. New file: `tests/Unit/TestActionsTest.php`, 12 tests covering gating, payload shape, TEST marker, no fake success (HTTP 422 and transport error), logs and repeat runs. They drive the real outbox worker against an in-memory events table; only HTTP is simulated.
- Pint: passed. Rector dry-run: clean. PHPStan: no errors.
- No version bump, no release. Live wp.test runs are left to Muse/the owner (R5).
