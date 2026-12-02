# Enterprise Connect — Progress

Living status of the build. **Only implemented, verified code is marked done.** Unimplemented work
is listed as planned/blocked, never done. See
[`ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md`](ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md) for the full
design and phase breakdown.

Last updated: 2026-12-02.

## Legend
✅ done & tested · 🧪 code written, tests pending · 🏗️ in progress · ⛔ blocked (needs portal/core/manual) · ⬜ not started

## Phase 0 — Scaffold
- ✅ `plugin.json` (slug `enterprise-connect`, addon `enterprise_connect`, 1.0.0, requires 4.4.1, namespace `LabelDesk\Addons\EnterpriseConnect\`).
- ✅ `config/enterprise-connect.php` (SSRF rules, HMAC window, OTP, throttle, webhook backoff, media limits, root-host fallback).
- ✅ `EnterpriseConnectServiceProvider` (config merge, views, migrations, enterprise permissions). Boots cleanly.
- ✅ `CHANGELOG.md` + `CHANGELOG.txt`, `README.md`.
- ✅ `ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md`, this progress doc.
- ✅ Phase 0 smoke test (provider boots, installs/activates, permissions registered) — `php vendor/bin/phpunit addons/enterprise-connect` → 1 test, 10 assertions OK.

## Phase 1 — Identity & root-host detection
- ✅ `enterprise_installations` migration + `EnterpriseInstallation` model (self node, known nodes, depth, role, root_domain/source).
- ✅ `NodeIdentity` (installation UUID + normalized canonical domain from `config('app.url')`, never the HTTP Host header; `hostMatchesCanonical()` for warnings only).
- ✅ `RootHostDetector` + `RootHostStatus`: portal-first, local-fallback, fail-closed (root requires our own domain to equal the registered root domain AND the portal's `is_root`). `sync()` persists to the self node.
- ✅ `EnterprisePortalContract` + `EnterprisePortalClient` (HTTPS-only to the hard-coded authority, addon-token auth, degrades to null when the portal endpoint is absent).
- ✅ Tests: portal-confirms-root, different-domain-root, fail-closed cross-check, fallback, unknown, Host-header-never-authorizes, sync-persists — `php vendor/bin/phpunit addons/enterprise-connect` → 8 tests, 34 assertions OK.
- ✅ Host-migration wiring (`HostMigration`) on top of `LicenseActivationService::transfer()`: preserves node_uuid (hierarchy identity), re-detects root at the new domain, rejects non-HTTPS.
- ✅ Production-lock for an unconnected child (`ProductionLock`) via a new core `PluginRegistry::writeGuard` consulted by `LicenseService::allowsWrites()` (so both `LicenseMiddleware` and the `EnforcesLicense` trait honour it).
- ✅ Core section hooks (`userFormSections`/`profileSections` + `writeGuards`) implemented in this repo (`PluginRegistry`, `AddonServiceProvider`, the two core blades). Documented in `MUSICDESK_PLATFORM_REQUIRED_CHANGES.md`.
- ✅ Tests: production lock blocks/unblocks writes, host migration preserves identity + re-detects root + rejects http. Full addon suite → 11 tests, 48 assertions OK. Core Licensing suite unaffected (1 pre-existing, date-sensitive failure in `FreeTrialTest`, present on clean tree).
- ⛔ Portal root-host endpoint (`POST /license/v1/enterprise/root-host`) — client ready; portal side specified in `MUSICDESK_LICENSING_PORTAL_UPDATES.md`, not in portal yet.

## Phase 2 — Connection & credentials ✅
- ✅ `enterprise_connections`, `enterprise_credentials` migrations + `EnterpriseConnection`/`EnterpriseCredential` models (secrets encrypted/hashed).
- ✅ `SsrfGuard` (HTTPS-only, blocks loopback/private/link-local/ULA/CGNAT/metadata, DNS-rebinding re-check, fail-closed on unresolvable), `RequestSigner` (HMAC-SHA256 canonical string, timestamp skew, single-use nonce replay guard).
- ✅ `CredentialService` (issue/rotate/revoke/verify; secret hashed + shown once; rotation invalidates old immediately), `OtpService` + `CredentialOtpMail` (email code, hashed, single-use, attempt-limited).
- ✅ `ChildOnboarding` (SSRF-checked connect handshake, stores encrypted secrets, unlocks production) + parent-side `ConnectController` (domain-bound credential, returns shared HMAC secret + depth + root) on `apiRoutes`.
- ✅ `ConnectToParent` settings page + `ProfileCredentials` My Profile panel (password → OTP → domain → issue, shown once; rotate/revoke), registered via `settingsTab` + `profileSection`.
- ✅ Tests: SSRF allow/block matrix, HMAC round-trip/tamper/stale/replay, credential lifecycle, OTP, parent+child handshake (401/403/200, encrypted-at-rest, unlock), Livewire flows. Suite → 22 tests, 115 assertions OK.
- ⛔ Portal addon-key validation at onboarding start uses existing `AddonLicenseService`; portal enterprise membership lookup documented for the portal doc.

## Phase 3 — White-label ✅
- ✅ `enterprise_user_settings`, `enterprise_whitelabel_requests`, `enterprise_domains` migrations + models.
- ✅ Node transport: `AuthenticateNode` middleware (symmetric HMAC auth keyed by client id, attaches verified peer) + `NodeTransport` (signed `toParent`/`toChild`, SSRF re-checked) — shared by Phases 3–6.
- ✅ `UserWhiteLabel` Livewire on the user-edit page (via `userFormSection`) — white-label dashboard + domain, QC module, child white-label; all enforced server-side in `WhiteLabelService` (not just the UI).
- ✅ `WhiteLabelService`: root authorizes locally; a child raises a request propagated up to the root; decision routed back down to the origin; loop guard via `hop_path`; idempotent by `request_uuid`; no domain live without `approved_by_root`.
- ✅ Inbound `WhiteLabelController` (request up / decision down) behind `node.auth`.
- ✅ Tests: root local-authorize, child raise+forward (signed), loop-guard drop, decision-applied-at-origin, inbound signature required (401 unsigned / 200 signed). Suite → 27 tests, 127 assertions OK.

## Phase 4 — Release API + propagation ✅
- ✅ `enterprise_release_mappings` + model (trusted "Submitted By … via https://child-domain" source).
- ✅ `ReleasePayload` (serialize) + `ReleaseMirror` (reconstruct via core `ReleaseService`/`TrackService`, `EntityResolver` find-or-create, `ServiceActor`); UPC/ISRC set from payload and preserved — never minted upstream; idempotent on (origin_node_uuid, origin_release_id).
- ✅ `MediaReceiver` chunked transfer: per-chunk sha256, in-order, running-size cap, assembled sha256 + exact size + sniffed-MIME allowlist; no public URLs (flows over the signed node channel). `ReleaseSubmission` child-side sender (streams audio per ISRC + artwork).
- ✅ Inbound `ReleaseController` (submit + media init/chunk/complete, attach via core `setAudio`/`setArtwork`) behind `node.auth`.
- ✅ Tests: mirror preserves UPC/ISRC + provenance + idempotency; media integrity/tamper/oversize/bad-MIME; signed submit endpoint creates mirror. Suite → 31 tests, 143 assertions OK.
- Note: real audio attach through `TrackService::setAudio` needs a real master (core `AudioInspector`); exercised by core track tests, not faked here.

## Phase 5 — QC propagation ✅
- ✅ `QcEvent` Eloquent observer (`QcEventObserver`) → `QcPropagator`. The core engine fires no Laravel events, so we react to its immutable audit rows and drive the SAME engine — never a second QC engine.
- ✅ Per-tier QC enable setting (`EnterpriseInstallation` self-node `meta.qc_enabled`, default on). Governs only this node's stage: **enabled** waits for reviewers and forwards on `completed`; **disabled** auto-accepts (`approveStep` with the service actor) then forwards. A disabled tier can never bypass another tier's QC.
- ✅ Up the chain: `onCompleted` forwards via `ReleaseSubmission` (origin identity + ISRC/UPC preserved); a mirror reaching the root (no parent) is approved enterprise-wide and cascades down. Inbound `release/finalize` endpoint puts a complete mirror into this tier's QC (`QcPropagator::ingest`).
- ✅ Down the chain: approval/rejection/return cascade to the child the release arrived from, hop by hop, preserving the original **reason** and the **deciding tier** (`source_domain`) unchanged. An upstream reject/return reopens this node's (closed) submission and makes the release editable again; an approval relays without reopening a passed release; the origin leaf is the end of the chain. Inbound `qc/decision` endpoint behind `node.auth` (parent-only).
- ✅ Tests: disabled auto-accept+forward, enabled wait-then-forward, rejection cascade preserving reason/source, approval relay without reopening, origin-leaf reopen + no further send, endpoint parent-signature required (401 unsigned / 200 signed). Suite → 37 tests, 165 assertions OK.

## Phase 6 — Webhooks ✅
- ✅ `enterprise_webhook_endpoints` (URL + encrypted secret + subscribed types), `enterprise_webhook_events` (unique `event_id`, per-install monotonic `sequence`, `version`, `received` flag), `enterprise_webhook_deliveries` (unique `(endpoint_id, event_id)`, attempts + `next_attempt_at`) + models.
- ✅ `WebhookEmitter`: `emit()` records a local event and fans out one pending delivery per active, subscribed endpoint; `ingest()` dedups inbound by `event_id` and marks it `received` so it is never re-delivered (loop prevention). Sequence is monotonic for ordering.
- ✅ `WebhookSigner` (HMAC-SHA256 over `timestamp\nbody`, timestamp + event-id + delivery-id headers) and `WebhookDispatcher` (`runDue`: ordered by sequence, SSRF-checked HTTPS, signed; retries on the configured backoff schedule; marks `dead` at the attempt cap — never retried forever).
- ✅ Background delivery via the core automatic-tasks loop (`backgroundTask('enterprise_webhooks', 1, …)`), no cron.
- ✅ Inbound `webhooks/receive` behind `node.auth`: idempotent by `event_id`, drops events whose `source_domain` is this install (loop guard). QC propagation emits `release.forwarded` / `qc.approved` / `qc.rejected` / `qc.reverted_user` (best-effort; a webhook failure never breaks QC).
- ✅ Tests: fan-out to subscribed endpoints only, monotonic sequence, ingest idempotency + no re-delivery, signed ordered delivery (signature verified), retry→backoff→dead at cap, signer tamper/stale/wrong-secret, receive idempotency + loop guard. Suite → 44 tests, 197 assertions OK.

## Phase 7 — Admin UI ✅
- ✅ `enterprise_audit_logs` table + model + `EnterpriseAudit` logger (append-only; actor name kept on the row). Logged at the connection handshake, QC config changes and webhook add/remove.
- ✅ Enterprise nav section (`Enterprise`) + full-page Livewire routes, permission-gated:
  - **Overview** (`enterprise.view`): root-host status + hierarchy (known nodes), parent link, connected children, pending white-label requests, domain authorization, recent release sync (sync monitoring), and the per-tier **QC config** toggle (`enterprise.manage`).
  - **Webhooks** (`enterprise.manage`): add endpoint (SSRF-checked URL; signing secret generated + shown once), pause/resume, remove, recent deliveries with status.
  - **Audit log** (`enterprise.view`): filterable, paginated enterprise audit trail.
- ✅ Tests: overview renders for an authorized user, all three pages forbidden without permission, QC toggle persists + is audited, webhook add (events parsed, secret shown once) + remove + audited, unsafe webhook URL rejected. Suite → 49 tests, 216 assertions OK.

## Phase 8 — Harden, docs, build ✅
- ✅ Descriptive docs written: `ARCHITECTURE.md`, `HIERARCHY.md`, `ROOT_HOST.md`, `ONBOARDING.md`, `CREDENTIALS.md`, `WHITE_LABEL.md`, `RELEASE_API.md`, `QC_PROPAGATION.md`, `WEBHOOKS.md`, `SECURITY.md`, `DATA_MODEL.md`, plus `MUSICDESK_PLATFORM_REQUIRED_CHANGES.md` and `MUSICDESK_LICENSING_PORTAL_UPDATES.md`.
- ✅ `CHANGELOG.md` + `CHANGELOG.txt` filled out for 1.0.0 (both ship in every zip).
- ✅ Full addon test run: **49 tests, 216 assertions OK**. Migrations validated by the suite (RefreshDatabase); all are create-if-missing and never drop.
- ✅ Signed build via `scripts/build-plugin.php` → `build/plugins/enterprise-connect-1.0.0.zip` (self-verifies on build).
- ✅ Verified end-to-end with the **portal** packager (`App\Licensing\PluginPackager::verifyFile` against `PluginKeys::publicKey()`): `slug=enterprise-connect version=1.0.0 addon_code=enterprise_connect requires=4.4.1`.

## Platform/portal changes tracker
- ✅ Core (this repo): `userFormSections`/`profileSections` hooks + `writeGuard` (production lock) + background-task/navigation reuse. See `MUSICDESK_PLATFORM_REQUIRED_CHANGES.md`.
- ⛔ Portal: root-host registration column + `/enterprise/root-host`, enterprise membership lookup, domain-authorization record, enterprise host-migration — **documented** in `MUSICDESK_LICENSING_PORTAL_UPDATES.md`, client ready and degrades safely; not yet in the portal.

## Build
- Signed package: `build/plugins/enterprise-connect-1.0.0.zip`. Rebuild:
  `php scripts/build-plugin.php addons/enterprise-connect --key=<plugin-signing.key> --out=build/plugins`
  (the signing key lives only on the portal side and is never committed).
