# Plugin auto-update — Adoology থেকে event পাঠালে সব WordPress সাইটে update suggest / auto update

Source: Notion Adoology Plans & Task (merged plan+task), page 431cc008-4b49-81ad-ba21-d0f89824babf. Owner approved implementation 2026-12-09.

> Owner-এর নির্দেশ, voice call 2026-12-09 ~10:36-10:38 +06: প্রথমে owner বলেছিলেন plan-এ যোগ করা লাগবে না, শুধু system কিভাবে কাজ করবে বুঝতে চেয়েছিলেন। বোঝানোর পর owner নিজেই বললেন — এখন এইটা plan-এ add করো। সেই অনুযায়ী Adoology Plans & Task-এ যোগ করা হলো।
Plan + Task একটাই merged page (আলাদা Task entry নয়)।

## 1. Owner যা বললেন (মূল model — এটাই ধরা হবে)

- Plugin-এর ভিতরে নিজে নিজে check করা updater রাখার দরকার নাই।
- Adoology থেকে plugin-কে event পাঠানো হবে — Adoology-তে বলে দেওয়া হবে "plugin update হয়েছে", একটা event fire হবে।
- ওই event যত জায়গায় plugin use করা হয়েছে — যত WordPress / WooCommerce সাইটে Adoology plugin install করা আছে — সব সাইটে পৌঁছাবে।
- Event পেয়ে প্রতিটা সাইটে auto update suggest হবে: "update করো" বলে দেখাবে, অথবা সাইটে auto-update চালু থাকলে automatically update হয়ে যাবে।
- Update-এর zip কোথায় থাকবে — এই প্রশ্নে owner পরিষ্কার করেছেন: zip file release-এই আছে। নতুন করে অন্য জায়গায় zip রাখা লাগবে না।

## 2. এখনকার অবস্থা (আজ যা আছে)

- Plugin WordPress.org-তে নাই — তাই WordPress-এর নিজের update system এটাকে update দেয় না।
- Release system: GitHub repo adoology/adoology-wp-plugin-এ v* tag push করলে .github/workflows/release.yml তিনটা version string মিলিয়ে দেখে, installable zip বানায়, GitHub Release-এ adoology-for-woocommerce-<version>.zip asset হিসেবে দেয়। যেমন v0.2.4 release live, zip সেখানেই আছে।
- Plugin-এর code-এ এখন কোনো self-updater নাই (2026-12-05-এ verify করা)।
- তাই আজ update মানেই হাতে কাজ: প্রতিটা সাইটে wp-admin > Plugins > Add New > Upload দিয়ে zip upload করে "Replace current with uploaded" করতে হয়। Production এখনো পুরোনো version-এ, wp.test-এও পুরোনো — শুধু এই হাতে-upload-এর কারণে।

## 3. System কিভাবে কাজ করবে (Flow)

1. নতুন plugin version তৈরি -> GitHub-এ v* tag -> Release তৈরি, zip Release asset-এ
2. Adoology-তে latest plugin version সেট হবে (version, Release zip-এর download URL, changelog — Release থেকেই নেওয়া)
3. Adoology থেকে EVENT FIRE: plugin_updated -> Adoology-তে connected প্রতিটা WooCommerce channel / WordPress সাইটে event পাঠানো হবে
4. সাইটের plugin event-টা receive করবে -> WordPress-কে জানাবে: এই plugin-এর নতুন version available -> wp-admin > Plugins-এ "Update available" suggest দেখাবে
5. Site owner Update Now click করলে: WordPress Release zip download করবে, পুরোনো version replace করে নতুনটা বসাবে; Connection / settings / data আগের মতোই থাকবে (update মানেই delete নয়)। অথবা সাইটে auto-update on থাকলে click ছাড়াই WordPress নিজে update করে নেবে
6. Update শেষ হলে সাইট Adoology-কে জানাবে: এখন কোন version চলছে -> Adoology-তে per-site version দেখা যাবে — কে update করেছে, কে করেনি

## 4. Event-এ যা যা থাকবে (Payload খসড়া)

- event: plugin_updated
- latest_version — যেমন 0.2.5
- download_url — GitHub Release-এর zip asset-এর URL (zip Release-এই থাকবে)
- changelog — এই version-এ কী বদলালো, Plugins screen-এ দেখানোর জন্য
- requires_wp / requires_php — সাইটের version মিললে তবেই update suggest হবে
- checksum (sha256) — download করা zip মিলিয়ে দেখার জন্য, Release workflow যেটা বানায়
- Event-টা signed থাকবে (connection-এর secret দিয়ে HMAC) — যাতে অন্য কেউ ভুয়া update event পাঠাতে না পারে। ভুয়া / unsigned event plugin ফেলে দেবে।

## 5. Adoology-র দিকের কাজ (আলাদা repo — এই worktree-র scope-এর বাইরে, contract শুধু মিলিয়ে রাখা)

- [ ] Latest plugin version রাখার জায়গা: version + Release zip URL + changelog
- [ ] "Plugin update হয়েছে" event fire করার action — সব connected WooCommerce সাইটে একসাথে পাঠানো
- [ ] Per-site delivery tracking: পাঠানো হয়েছে / receive করেছে / update হয়েছে / fail / offline
- [ ] Fail / offline সাইটে retry
- [ ] Adoology-তে per-site current plugin version-এর list

## 6. WordPress সাইটের দিকের কাজ (এই repo-র scope — শুধু event receive করার অংশ)

Owner-এর model অনুযায়ী plugin-এ polling updater থাকবে না। কিন্তু Adoology-র event receive করার জন্য plugin-এ একটা ছোট receiver অংশ লাগবেই:

- [x] Event receive করার endpoint — signed event verify করে নেবে
- [x] Event পেলে WordPress-এর update transient-এ update-টা বসানো, যাতে Plugins screen-এ native "Update available" দেখায় আর Update Now / auto-update — দুটোই WordPress নিজে করে
- [x] Download WordPress নিজেই করবে Release zip URL থেকে — plugin নিজে file replace করবে না
- [x] Update-এর পর Adoology-কে নতুন version জানানো (Section 3, ধাপ 6)

> খোলা যাচাই: কোনো সাইট event চলার সময় offline থাকলে বা event miss করলে, সেই সাইট update-টা কিভাবে পাবে — শুধু retry-তেই হবে, নাকি সাইট Adoology-র সাথে পরের sync-এ latest version-টাও দেখে নেবে? Owner-এর model বদলানো ছাড়া এই safety-টা ঠিক করতে হবে। (Sync-এর সময় version check polling updater নয় — existing sync-এর সাথে piggyback হলে সেটা আলাদা; report-এ পরিষ্কার করে লিখবে কোনটা করা হলো।)

### Section 6 implementation notes (branch feature/plugin-update-event-receiver, 2026-12-09)

Code-complete with unit tests. The section 8 browser checks on wp.test are still the owner's job.

- Receiver: `POST /wp-json/adoology/v1/plugin-update`. The `X-Adoology-Signature` header carries hex HMAC-SHA256 of the raw body, keyed with the connection's webhook secret. This is the same scheme as `/blocklist-sync` and `/revoke-key`, now shared in `src/SignedRequest.php`. The body's `connection_id` must match this site, and `timestamp` must be within 300 s. Unsigned, invalid or stale events get 401. A signed event with bad release fields gets 422, and a wrong event name gets 400.
- Payload: `event` = `plugin_updated`, `connection_id`, `timestamp`, `latest_version`, `download_url`, `checksum_sha256`, `requires_wp`, `requires_php`, `changelog`. `download_url` must be exactly `https://github.com/adoology/adoology-wp-plugin/releases/download/v{version}/adoology-for-woocommerce-{version}.zip`.
- WordPress integration: the plugin header has `Update URI: https://adoology.com/adoology-for-woocommerce`. The `update_plugins_adoology.com` filter feeds every WordPress update check. When an event arrives, the stored `update_plugins` transient is patched at once. The update is offered only if it is newer than the running version and `requires_wp` / `requires_php` pass. WordPress itself does the download and install, through Update Now or auto-update.
- Checksum: on WordPress 6.4+ (`pre_unzip_file` filter), the downloaded ZIP's SHA-256 is checked before unpacking, and a mismatch aborts the install. On 6.2–6.3 there is no hook for this, so the HTTPS download is installed without the check. The release workflow now also publishes `adoology-for-woocommerce-{version}.zip.sha256`.
- Version report: `POST /v1/channel-connections/{id}/plugin-version` with `{plugin_version, previous_version, wp_version, php_version}`. It runs once in the background after the first admin load of a new version. If it fails, the existing hourly connection health check retries it.
- Missed events: the existing hourly health check (`GET /v1/channel-connections/{id}`) accepts `meta.plugin_release = {payload: "<raw signed event JSON>", signature: "<hex>"}`. The same verifier applies it. No new polling loop or cron was added. This needs the backend to include that field.
- Signing secret (fixed in 0.4.0, found while preparing the release on 2026-12-10): since 0.3.0, Connect Store finds the connection with a read-only list lookup, which hands out no secret, so lookup-connected sites (wp.test included) rejected every signed event. The plugin now stores `meta.webhook_secret` (64 hex) from the authenticated `GET /v1/channel-connections/{id}`. It reads it right after Connect Store and on every hourly check, and a different valid value replaces the old one (rotation). **Backend must return `meta.webhook_secret` on that single-connection read.** Until it does, events are rejected and only the version report works.
- Open: Plugin Check reports `plugin_updater_detected` (ERROR) for the `Update URI` header. Any self-hosted update path is not allowed in plugins hosted on WordPress.org, so a WordPress.org build would need this receiver removed.

## 7. একবারের Bootstrap

- এখন যেসব সাইটে পুরোনো version চলছে (production-এ পুরোনো, wp.test-এ 0.2.2), সেগুলোতে event receiver-ই নাই — তাই প্রথম receiver-ওয়ালা version-টা ওই সাইটগুলোতে একবার হাতে install করতেই হবে।
- তার পরের প্রতিটা update এই event system দিয়েই যাবে।

## 8. Acceptance Checks (browser test ছাড়া Done নয়)

- [ ] Test সাইট (wp.test): Adoology থেকে event fire করে দেখা — Plugins screen-এ update suggest এসেছে
- [ ] Update Now click করে দেখা — Release zip download হয়ে version বদলেছে, connection / settings ঠিক আছে
- [ ] Auto-update on করা সাইটে click ছাড়াই update হয়েছে
- [ ] Adoology-তে per-site version তালিকায় নতুন version দেখা যাচ্ছে
- [ ] Offline থাকা সাইট পরে online হয়ে update পেয়েছে (retry কাজ করেছে)
- [ ] ভুয়া / unsigned event পাঠিয়ে দেখা — plugin নেয়নি

## 9. সম্পর্কিত আগের সিদ্ধান্ত

- Update করলে data / connection মুছে যাবে না — cleanup শুধু Delete / uninstall-এ। Disconnected plugin update করলেও disconnected-ই থাকবে।
- Release মানেই GitHub tag + Release zip — এই plan সেই Release zip-কেই download source ধরেছে, নতুন কোনো zip hosting না।
