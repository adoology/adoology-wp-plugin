# Plugin Test actions — Abandoned Cart Check + Checkout/Order Check

- **Source:** Notion "Adoology Plans & Task", page `432cc008-4b49-8161-975a-d1a4b20b0855`
- **Owner approved:** 2026-12-10
- **Status:** In Progress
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

- [ ] The actions are visible and active ONLY when the store is connected.
- [ ] Capability `manage_options` (WP admin only).
- [ ] When the store is disconnected, the buttons are disabled and the page shows the reason.

### 2.2 Action 1: Abandoned Cart Check

- [ ] Build a dummy abandoned-cart payload and send it through the EXACT SAME production code path as a real abandoned cart: same payload builder, same `ApiClient`, same endpoint.
- [ ] NO shortcut or test-only path. If the real flow is broken, this test must fail too.
- [ ] AUDIT FIRST: find the real abandoned-cart classes/methods (start in `src/IncompleteOrders.php` and `src/ApiClient.php`) and REUSE them. Report exactly which classes/methods were reused.

### 2.3 Action 2: Checkout/Order Check

- [ ] Same principle for the real order-created flow.
- [ ] Audit the real order sync path (look at `src/Events.php`, `src/OrderForm.php`, `src/ApiClient.php`), reuse its payload builder and endpoint, and report what was reused.

### 2.4 Dummy data

- [ ] Customer name "TEST — Plugin Test".
- [ ] A clearly fake TEST phone and TEST email that the real payload validators accept.
- [ ] 1–2 dummy items, totals, a checkout/session id.
- [ ] Only fields the real payload already has. NO invented fields.
- [ ] A TEST marker in every place the real payload supports (name, note, identifier), so the records are findable and deletable in Adoology.
- [ ] The payload goes ONLY to the Adoology API. No other real-world side effects.

### 2.5 Confirm step

- [ ] A confirm step before each run, because a run creates real data in Adoology: a confirm dialog/screen that names what will be sent.
- [ ] No run without confirm.

### 2.6 Result UI

- [ ] Show the REAL API response: HTTP status plus response body / error summary.
- [ ] An API error makes the test show FAILED with the real error. Never fake success.
- [ ] The page shows each action's last-run time and last result.

### 2.7 Logging

- [ ] Every run is written to the plugin Logs (use `src/Logger.php` / the existing Logs mechanism): action, time, payload summary, response.

### 2.8 Repeat runs

- [ ] Follow the real flow's existing session/checkout binding and idempotency behaviour. Do not invent a parallel mechanism.
- [ ] Document what happens on repeat runs.

### 2.9 Stop condition

**STOP AND REPORT, do not improvise,** if the real abandoned/order code paths cannot be reused without changing production behaviour.

## 3. Tests (all must pass)

Unit tests for:

- [ ] (a) Gating: when not connected, the actions are disabled/blocked; a non-admin capability is blocked.
- [ ] (b) Payload shape: the test payload matches the real builders' output shape (same keys/format).
- [ ] (c) The TEST marker is present in the payload.
- [ ] (d) No fake success: a simulated API error surfaces as a failed result that carries the real error.
- [ ] (e) A run writes a Logs entry.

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
