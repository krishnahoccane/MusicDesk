# MusicDesk Enterprise Connect — Initial Architecture Assessment

**Addon:** `enterprise-connect` (code `enterprise_connect`), version **1.0.0**
**Author:** MusicDesk · **Date:** 2026-12-02
**Status of this document:** living assessment, written *before* implementation. It records the
existing architecture, the reusable surface, the required core + portal changes, the conflicts,
the data model, the security model, and a phased plan. Progress against it is tracked in
[`ENTERPRISE_CONNECT_PROGRESS.md`](ENTERPRISE_CONNECT_PROGRESS.md). Nothing here is marked "done";
only implemented code is marked done, and only in the progress doc.

---

## 0. What Enterprise Connect is

A **chain-based multi-tier label hierarchy** over installations of MusicDesk/LabelDesk:

```
Label A (root host)  ──▶  Label B  ──▶  Label C  ──▶  Label D  ──▶  Label E
   (parent of B)         (child of A,     (child of B,   ...)
                          parent of C)
```

- Each installation is a **separate MusicDesk install** with its **own database and release
  records**. There is no shared database.
- Each child talks **only to its immediate parent** (never to the grandparent or root directly).
- Releases, metadata edits, takedowns and QC decisions **propagate up the chain** (child → parent
  → … → root) and approval/rejection/revert propagate **back down**.
- The **root host is auto-detected** by comparing the installation's normalized domain against the
  domain registered as the enterprise root for its license in the **licensing portal**
  (`MusicDesk-Frontend`). There is no manual "I am the host" switch.
- White-label configuration (per child) is requested up the chain and **centrally approved at the
  root (Label A)**.

The addon is an **orchestration + transport layer**. It must **reuse** the core release pipeline
and the v4.4.1 Quality Control engine — it must not build a second release engine or a second QC
engine.

---

## 1. Existing architecture (as found)

### 1.1 Addon framework (clean, mature)

- Addons live in `addons/<slug>/` with a `plugin.json` manifest and a service provider extending
  `App\Plugins\AddonServiceProvider` (`app/Plugins/AddonServiceProvider.php`).
- Manifest required fields (validated by `PluginManifest` and the portal's `PluginPackager`):
  `slug`, `name`, `version` (semver), `addon` (`^[a-z0-9_]{2,40}$`), `namespace`
  (`^LabelDesk\Addons\[A-Z][A-Za-z0-9]*\\$`), `provider` (must start with namespace), `requires`
  (min core version), `description`, `author`.
- Extension points on `AddonServiceProvider` / `PluginRegistry`
  (`app/Plugins/PluginRegistry.php`):
  - `webRoutes()` — signed-in pages (`web,auth,auth.session,active,license,plugin:<slug>`).
  - `guestRoutes()` — public session pages (sign-in style).
  - `apiRoutes()` — **stateless `/api` routes, no session/CSRF** — this is where child↔parent
    traffic lands. We authenticate it ourselves (HMAC + client credentials).
  - `views()`, `migrations()`, `translations()`, `navigation(section,item,after)`,
    `permissions(key,label,map)`, `settingsTab(route,label,icon,can)`, `loginButton()`,
    `dashboardWidget()`.
  - `backgroundTask(name,minutes,callable,label)` — periodic work **with no cron/queue worker**,
    run by `AutomaticTasks` after a response. This is how we drive sync, webhook retries and
    check-ins.
  - `fileSource(resolver)` — serve a track master that is not on the local disk. Consumed by
    `CatalogFileController::file()`.
- Lifecycle hooks: `activate()` (after migrations), `deactivate()`, `uninstall()`.
- Settings are stored in the **core `settings` table** via `App\Services\SettingsService`
  (`group.key`), with a typed `encrypted` value (`Crypt::encryptString`) for secrets. Addons may
  also use their own migration columns with Eloquent's `encrypted` cast (as `LicenseActivation`
  and `Plugin` do).
- **Reference addons:** `rest-api` (stateless API, token auth, custom error JSON, per-credential
  throttle, `Auth::setUser` for scoping), `pdl-distribution` (external HTTP API, state-machine
  deliveries driven by a background task, encrypted settings), `media-storage` (`fileSource` +
  `Track::saved`/`Release::saved` hooks), `incoming-webhooks` (inbound signed webhooks),
  `sso` (OIDC, JWT/Ed25519 verify), `bulk-upload`.

### 1.2 Release pipeline (reuse targets)

- `App\Services\Catalog\ReleaseService` — release content CRUD (`create`, `update`, `setArtwork`,
  `delete`, `restore`, `ensureEditable`). Disk `local`.
- `App\Services\Catalog\TrackService` — track CRUD + `setAudio()` + `ensureIsrcAvailable()`.
- `App\Services\Catalog\ReleaseWorkflow::checklist()` — submit-readiness completeness gate.
- `App\Services\Distribution\DistributionService` — **takedowns are per-store** at the delivery
  layer (`request_takedown`/`confirm_takedown`/`cancel_takedown`), **not** a release status.
  `DeliveryStatus` enum: `Pending/Delivered/Live/Rejected/TakedownRequested/TakenDown`.
- `App\Enums\ReleaseStatus`: `Draft, Submitted, InReview, Approved, Rejected (="Changes
  requested"), Ready (="Ready for delivery")`. Editable only in `Draft`/`Rejected`.
- **Media storage:** audio on `local` disk at `releases/{id}/audio/{uuid}.{fmt}` with
  `audio_mime/size/sample_rate/bit_depth/channels`; artwork re-encoded `.jpg` + `-thumb.jpg` +
  untouched `-original.ext`. Served privately via `CatalogFileController` (policy-gated), with the
  `fileSource` fallback hook for off-server masters.

### 1.3 ISRC / UPC — already "mint once, preserve"

- **No code anywhere mints ISRC or UPC.** `App\Support\Identifiers` only *normalizes* and
  *validates* (`isValidIsrc` 12-char; `isValidUpc` 12–13 digit GTIN mod-10).
- `releases.upc` is `UNIQUE` and fillable; set at the form / rest-api / bulk-upload layers and
  preserved verbatim on update.
- `tracks.isrc` (12 chars, indexed, **not** unique — compilations may reuse) is validated by
  `TrackService::ensureIsrcAvailable()`; a null ISRC is simply stored null. Never regenerated.
- **Implication:** the enterprise requirement "ISRC/UPC generated once at origin, never
  regenerated upstream" is *native behavior*. Our job is only to (a) carry the origin's
  `upc`/`isrc` in the propagation payload and set them when creating the upstream mirror release,
  and (b) never call any mint step upstream (there is none to call).

### 1.4 Quality Control engine v4.4.1 (reuse target — the QC engine)

- `App\Services\Qc\QcWorkflowEngine` — plain injectable service. **Resolve it and call it**:
  `submit`, `resubmit`, `approveStep`, `reject`, `revertToStep`, `revertToUser`, `addComment`,
  `canAct`, `canView`. Each transition is a `lockForUpdate` transaction, re-checks authority, and
  **is the only code that mutates `Release.status`**. Throws `CatalogException` (a
  `RuntimeException`) on rule violations.
- Models: `QcSubmission` (per-revision, frozen `workflow_snapshot`, `current_step`, `status`),
  `QcStepExecution`, `QcWorkflow`/`QcStep`/`qc_step_user` (the Settings → QC Workflow builder),
  `QcComment`, and **immutable `QcEvent`** audit rows (every transition writes one; action codes
  include `submitted, approved, rejected, reverted_step, reverted_user, resubmitted, completed,
  takedown_requested, taken_down`).
- `QcWorkflow::current()` is the single gate: if no active workflow exists, `submit()` throws —
  this is the natural "QC disabled at this tier" state.
- **No Laravel events are dispatched by the engine.** Side effects are DB rows + `ActivityLogger`
  + `QcNotifier` emails. **→ For enterprise webhook/propagation triggers we attach an Eloquent
  observer to `QcEvent` (and/or `QcSubmission`)**, which is the clean, non-invasive reactive hook.
  (Alternative considered and rejected: modifying the engine to dispatch events — more invasive,
  and an observer on the immutable audit row is strictly as reliable.)
- QC queue "Submitted By": the queue reads `latestQcSubmission.submitter` (a local `User`). For
  enterprise we must show `Name + via https://child-domain` from **trusted installation metadata**
  (our mapping row), never a user-supplied URL (see §4, requirement 11).

### 1.5 Licensing & installation identity (reuse targets)

- **Trait name correction:** the license-enforcement trait is
  `App\Livewire\Concerns\EnforcesLicense` (NOT `App\Support\EnforcesLicense` as the task brief
  stated). `ensureLicenseAllowsWrites()` and `ensureFeature($feature)`. Non-Livewire code uses
  `app(LicenseService::class)->canUse()/allowsWrites()` directly.
- `App\Services\License\LicenseService` — facade: `canUse($feature)`, `allowsWrites()`,
  `snapshot()`.
- **Installation identity:** `App\Services\Installation\InstallationState::installationId()` — a
  stable UUID in the install lock file. This is our per-installation identity.
- **Canonical domain:** `App\Services\License\Data\ActivationContext::normalizeDomain(url)` —
  lowercase, strip scheme/path/port/`www.`/trailing dot, **identical rules to the portal**. The
  installation's own URL is `config('app.url')` (baked into `LicenseActivation.application_url` at
  activation; the signed token's `dom` claim is the authoritative licensed domain). **The HTTP
  Host header is used nowhere in licensing** — confirmed by grep. So for root-host detection we
  compare `normalizeDomain(config('app.url'))` against the portal-registered root host domain, and
  **never trust the request Host for authorization** (we may read it only to warn on mismatch).
- **Host migration** already exists: `LicenseActivationService::transfer()` (same `installationId`,
  release old domain + activate new, rollback on failure; offline activations can't transfer). The
  portal side is `ActivationService::move()` (max 3 moves / 30 days) plus a same-`instance_id`
  10-minute handover window.
- **Addon activation key flow:** `App\Plugins\AddonLicenseService` — `activate(Plugin,key)`,
  `checkIn()`, `valid()`, `release()`, `verify()` (Ed25519; requires `typ=addon`, `addon`
  matches, `dom` equals installation domain). Keys `LDAD-…`. Portal endpoints
  `/api/license/v1/addons/{activate,check-in,deactivate}`.

### 1.6 Licensing portal (`MusicDesk-Frontend`) — current state

- Routes under `license/v1` → `Api\LicenseServerController`: `activate`, `check-in`, `deactivate`,
  `deactivate/code`, `updates/check`, `updates/download`, `public-key`, `addons/*`, and `report`.
- `License` (statuses pending/active/suspended/revoked; `domainLimit()` from
  `domains_included`+`domains_extra`; `parent_id`/`addon_id` link **add-on licenses to a main
  license**, NOT hosts). `LicenseActivation` = **a domain a license may run on**
  (pending/active/deactivated; `instance_id`, `environment`). **Domains ARE activation rows —
  there is no `license_domains` table.**
- `App\Licensing\ActivationService` — `add()` (pre-approve a pending domain), `activateInstall()`
  (the install's `/activate`; enforces `require_registered_domains`, `domain_in_use`,
  staging-is-free, production domain-limit), `move()` (portal-driven domain move), `tokenFor()`
  (issues the signed license token).
- **`primary_domain`** exists only as a checkout/order field — the first domain pre-approved on a
  new license. It is NOT persisted as a flag; there is **no root-host concept, no is_primary
  column, no host hierarchy, and no "is domain X the root host?" endpoint.**
- **Packaging/signing:** `App\Licensing\PluginKeys` (public key must equal the app's compiled
  `LicenseAuthority::PLUGIN_PUBLIC_KEY = ccJGVU14pvwFlkYX0R1D3amoXck0gvvwiRDGiSf65qc=`),
  `App\Licensing\PluginPackager::verifyFile()` — a `<slug>/` folder with `plugin.json` +
  `signature.json`, every file sha256-listed and Ed25519-signed; limits (2..5000 files, ≤200MB,
  no symlinks, no `..`/absolute/backslash). `prepare()` can sign an unsigned folder zip
  server-side. Our produced zip must pass this. Local build: `scripts/build-plugin.php
  addons/enterprise-connect --key=<plugin-signing.key>` (signs with the key at
  `MusicDesk-Frontend/storage/app/private/plugin-signing.key`, then re-opens to prove it installs).

---

## 2. Reusable components (summary table)

| Need | Reuse (do NOT duplicate) | How |
|---|---|---|
| Create/update release & tracks upstream | `ReleaseService`, `TrackService` | inject + call; set `upc`/`isrc` from payload |
| Completeness gate | `ReleaseWorkflow::checklist()` | call before mirroring/submitting |
| QC submit/approve/reject/revert | `QcWorkflowEngine` | resolve + call with a service `User` actor |
| React to QC transitions | Eloquent observer on `QcEvent` | enqueue propagation + webhooks |
| Takedowns | `DistributionService` | reuse transitions; map enterprise takedown → store actions |
| Off-server media | `fileSource()` hook | serve child-origin masters if needed |
| Installation identity | `InstallationState::installationId()` | our node id |
| Canonical domain + normalize | `ActivationContext::normalizeDomain()` | root-host detection |
| Host migration | `LicenseActivationService::transfer()` + portal `move()` | secure migration |
| Addon licensing | `AddonLicenseService` | gate the whole addon on the enterprise key |
| Secret storage | `SettingsService` `encrypted` / `encrypted` cast | client secrets, HMAC keys |
| Feature gate | `LicenseService::canUse()` / `EnforcesLicense` concern | guard write paths |
| Background work | `backgroundTask()` | sync loop, webhook retries, check-ins |
| Permissions | `permissions()` | enterprise.* permissions |
| Settings UI | `settingsTab()` | Enterprise QC config, connection |
| Nav section | `navigation('Enterprise', …)` | admin UI section |

---

## 3. Required integrations

### 3.1 Core app changes (this repo — implement where clean, document the rest)

1. **Profile + User-edit injection hook (REQUIRED — no hook exists today).** Both
   `App\Livewire\Users\Form` (`/users/{id}/edit`) and `App\Livewire\Profile\Edit` (`/profile`) are
   core Livewire components with no extension point. Add two `PluginRegistry` section hooks
   (`userFormSections` / `profileSections`) rendering registered Blade views (passed the subject
   `$user`), stacked at the bottom of `users/form.blade.php` and `profile/edit.blade.php`. This
   lets the addon render:
   - On `/users/{id}/edit`: white-label toggles (Enable white-label dashboard + domain, Enable QC
     module, Enable child white-label) — **enforced server-side** by the addon.
   - On `/profile`: the Enterprise Connect Credentials panel (password → OTP → domain → issue
     Client ID/Secret).
   These are small, generic, reusable hooks (other addons benefit too). **Implemented in this
   repo**; also written up in `MUSICDESK_PLATFORM_REQUIRED_CHANGES.md`.
2. **Production lock for an unconnected child (REQUIRED).** A child installation must lock
   production writes until it is connected to its parent. Preferred clean approach: the addon
   registers no new middleware on core routes (not possible via current hooks), so we gate at the
   addon boundary + a core hook. Two options, decided during Phase 1:
   - (a) a `PluginRegistry` "write guard" hook consulted by `LicenseMiddleware`/a global middleware
     (small core change), or
   - (b) the addon's own global middleware pushed via the service provider `boot()` using
     `$kernel->pushMiddleware` / route middleware group append.
   Whichever is cleanest and least invasive; documented either way.
3. **(Optional, nice-to-have) release-page action hook** so the addon can surface enterprise
   status on the core release page. Not required for v1; documented as optional.

### 3.2 Portal changes (`MusicDesk-Frontend` — mostly documented, apply where clean)

The portal has **no** host-hierarchy today. Required additions (full spec, migrations, and API
contracts go in `MUSICDESK_LICENSING_PORTAL_UPDATES.md`):

1. **Root-host registration per license** — a way to mark one registered domain (activation) as
   the enterprise **root host** (e.g. `is_root_host` boolean on `license_activations`, or an
   `enterprise_root_domain` column on `licenses`).
2. **Root-host / domain-authorization endpoint** — `GET /license/v1/enterprise/root-host` (token
   or key authenticated) answering: *is my normalized domain the registered root host for this
   license, and what is the registered root host domain?* Fail-closed, signed response.
3. **Enterprise domain authorization** — endpoints to request/approve a child/white-label domain
   centrally (ties to white-label requests propagating to root). The portal is the source of truth
   for which domains are authorized.
4. **Secure host migration for enterprise** — builds on the existing `move()`/`transfer()` +
   handover window; add an enterprise-aware variant that preserves hierarchy identity.

Because these are portal-side, v1 of the addon will **degrade gracefully**: where the portal
endpoint is absent, root-host detection falls back to a locally-configured, portal-key-verified
value and logs that the portal endpoint is pending. No feature is faked.

### 3.3 Manual-admin steps (documented, not code)

- Registering the enterprise license, the root host domain, and issuing the enterprise addon key
  in the portal admin.
- Installing `plugins.signing_key_path` on the portal for server-side signing (or using the local
  build script with the key file).

---

## 4. Mapping the 22-part spec to design (condensed)

| # | Requirement | Design |
|---|---|---|
| 1 | Chain hierarchy (A→B→C→D→E), own DB/records, ≥4 levels | `enterprise_installations` (self node + known nodes), `enterprise_connections` (immediate parent only); each node stores its own identity + parent endpoint |
| 2 | Root-host auto-detection via portal; never trust Host; host migration | compare `normalizeDomain(app.url)` to portal root host; reuse `transfer()`/`move()` |
| 3 | Enterprise admin UI (root) | addon-owned `Enterprise` nav section + pages (overview, hierarchy, connected installs, white-label requests, domain auth, allowance, QC config, sync monitoring, webhook logs, audit logs) |
| 4 | White-label config on `/users/{id}/edit`, server-side enforcement | core section hook + `enterprise_user_settings`; every setting checked server-side |
| 5 | White-label requests propagate to root for approval | `enterprise_whitelabel_requests` forwarded up-chain; no child domain activates without root authorization |
| 6 | Child flow: key→portal validate→detect child→lock prod→config→connect | addon key via `AddonLicenseService`; production lock (§3.1.2); settings page for Parent Endpoint/Client ID/Secret; "Connect to Parent" validates + unlocks |
| 7 | Credential generation under My Profile | password check → email OTP → confirm authorized domain → issue Client ID/Secret (secret **hashed at rest**, shown once; rotation invalidates old immediately) |
| 8 | Release API reuses core pipeline; preserve origin/local/parent IDs + ISRC/UPC; secure chunked media | reuse `ReleaseService`/`TrackService`; `enterprise_release_mappings` keeps originating install id, local release id, parent/upstream ids; chunked upload with integrity + MIME + size checks, no public URLs |
| 9 | Multi-tier QC propagation; per-tier enable governs only its stage; disabled=auto-accept+forward; revert cascade preserves reason/source | drive `QcWorkflowEngine`; each node's enterprise-QC setting gates only its own stage; disabled → auto-`approveStep` then forward; cascade honors each tier's setting |
| 10 | Webhooks (events list), HMAC, timestamp, event IDs, idempotency, retries, history, loop/dup prevention, ordering/version, ack | `enterprise_webhook_endpoints/events/deliveries`; HMAC-SHA256 sig; replay window; per-event UUID + idempotency keys; retry with backoff via background task; hop/loop guard |
| 11 | QC "Submitted By": Name + via https://child-domain from trusted metadata; direct uploads show no URL | render from `enterprise_release_mappings` → connection domain, never a user-supplied field |
| 12 | Metadata edits + takedowns travel same up-chain path | reuse `ReleaseService::update` + `DistributionService`; propagate as enterprise events |
| 13 | Suggested tables | see §5 (schema inspected first; only what's needed) |
| 14 | Security | §6 |
| 15 | Tests (~28 scenarios, 4-level chain) | §7 |
| 16 | Docs (15 files) | §8 |

---

## 5. Data model (addon-owned tables; all create-if-missing, never dropped)

Inspected core schema first: no existing enterprise/hierarchy/provenance columns, so the addon owns
all of the following. FKs to core `users`/`releases` where local; cross-install references are
stored as opaque ids/domains (never cross-DB FKs). All migrations rollbackable via guarded
`hasTable`; `down()`/`uninstall()` keep data (records of what was exchanged).

- `enterprise_installations` — nodes known to this install: `node_uuid` (installationId),
  `domain` (normalized, unique), `role` (root|intermediate|leaf), `display_name`, `is_self`,
  `depth`, timestamps.
- `enterprise_connections` — the immediate-parent connection (and, on a parent, its child
  connections): `direction` (to_parent|from_child), `remote_domain`, `remote_node_uuid`,
  `parent_endpoint` (HTTPS, SSRF-checked), `client_id`, `client_secret_hash`, `hmac_secret`
  (encrypted), `status` (pending|connected|revoked), `connected_at`, `last_check_in_at`.
- `enterprise_domains` — authorized/known domains and their authorization state (local cache of
  portal truth): `domain`, `kind` (root|child|whitelabel), `authorized`, `authorized_by_root`,
  `source`.
- `enterprise_credentials` — issued client credentials (for inbound children):
  `client_id` (unique), `client_secret_hash`, `authorized_domain`, `user_id`, `last_rotated_at`,
  `revoked_at`.
- `enterprise_user_settings` — per-user white-label config: `user_id`, `whitelabel_enabled`,
  `whitelabel_domain`, `qc_module_enabled`, `child_whitelabel_enabled`, `approved_by_root`.
- `enterprise_release_mappings` — provenance + routing: `release_id` (local, nullable),
  `origin_node_uuid`, `origin_release_id`, `origin_domain`, `parent_node_uuid`,
  `upstream_release_id`, `isrc_set` / `upc` (carried), `qc_state`, timestamps. **This is the
  trusted source for the "via https://child-domain" label.**
- `enterprise_webhook_endpoints` — `url` (HTTPS, SSRF-checked), `secret` (encrypted),
  `events` (json), `active`.
- `enterprise_webhook_events` — canonical outbound event log: `event_uuid`, `type`, `payload`
  (json), `version`, `occurred_at`, `source_node_uuid`, `hop_path` (json, loop prevention).
- `enterprise_webhook_deliveries` — per-endpoint delivery attempts: `event_uuid`, `endpoint_id`,
  `status`, `attempts`, `next_attempt_at`, `response_code`, `idempotency_key`, `delivered_at`.
- `enterprise_whitelabel_requests` — `user_id`/`subject`, `requested_domain`, `origin_node_uuid`,
  `status` (pending|approved|rejected), `decided_by`, `decided_at`, `reason`.
- `enterprise_audit_logs` — enterprise-specific immutable audit: `actor`, `action`, `node_uuid`,
  `domain`, `meta` (json), `created_at` (insert-only, like `QcEvent`).

Transactions wrap multi-row writes; unique constraints on `(node_uuid)`, `(client_id)`,
`(event_uuid)`, `(release_id)` mappings as appropriate.

---

## 6. Security model

- **Transport:** HTTPS-only for all parent/child/webhook calls (reuse `LicenseApiClient`'s
  HTTPS-only philosophy). Reject plaintext endpoints.
- **SSRF protection on parent-endpoint + webhook URLs:** a dedicated validator rejecting
  non-HTTPS, `localhost`/loopback, RFC1918 private ranges, link-local `169.254.0.0/16` +
  `fe80::/10`, ULA `fc00::/7`, cloud metadata `169.254.169.254`/`[fd00:ec2::254]`, `.local`/
  `.internal`, and resolving-to-private hostnames (resolve + re-check at request time to defeat
  DNS rebinding). Allow only approved HTTPS hosts.
- **Authentication between nodes:** client credentials (Client ID + hashed Secret) issued per
  authorized domain, plus **HMAC-SHA256** request signatures over
  `method|path|timestamp|nonce|body-sha256`, with a replay window (timestamp skew ≤ 5 min) and a
  seen-nonce cache. Event IDs + idempotency keys make retries safe.
- **No cross-enterprise data access:** every inbound request is scoped to the connection's
  authorized domain/credential; a release mapping is only readable/writable by its own chain.
- **Secret storage:** client secrets **hashed at rest** (shown once); HMAC/webhook secrets
  `encrypted` at rest. Rotation invalidates the old secret immediately.
- **Rate limiting / auth throttling:** per-credential throttle (not per-IP — mirror rest-api's
  `ThrottleToken` lesson that Laravel's `throttle:` sees only the IP), plus auth-attempt throttle
  on connect/credential/OTP flows.
- **Authorization never trusts the HTTP Host header** — root-host decisions use the
  portal-registered domain + normalized `config('app.url')`.
- **Audit logging:** `enterprise_audit_logs` + reuse of core `ActivityLogger` and `QcEvent`.
- **Credential rotation/revocation** endpoints + UI; revocation cascades (a revoked connection
  stops all propagation and webhooks for that chain).

---

## 7. Test plan (≈28 scenarios, 4-level chain in one test DB)

Tests run under the `Addons` phpunit testsuite (sqlite `:memory:`). We simulate a 4-level chain
(A→B→C→D) in-process by representing each node's identity + routing with addon models and
faking HTTP between nodes (`Http::fake`), reusing real `ReleaseService`/`TrackService`/
`QcWorkflowEngine` against the single test DB. Scenarios: root vs child activation; invalid
license; domain allowance + duplicate; host migration; parent connection validate/unlock;
credential issue/rotation/revocation + OTP; QC enabled/disabled per tier; multi-tier submission;
ISRC/UPC preservation across hops; approval/rejection propagation; revert cascade (reason/source
preserved); metadata edit + takedown propagation; webhook idempotency/retry/ordering/loop-
prevention/HMAC/timestamp; cross-enterprise access denial; SSRF rejection; revocation stops flow.

Dev-mode licensing is mocked (per memory: mock licensing in dev; set
`labeldesk.product.version` in `setUp` if core version < addon `requires`).

---

## 8. Documentation deliverables (15 files, in `addons/enterprise-connect/docs/`)

1. `ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md` (this file) · 2. `ENTERPRISE_CONNECT_PROGRESS.md`
· 3. `ENTERPRISE_CONNECT_ARCHITECTURE.md` · 4. `ENTERPRISE_CONNECT_HIERARCHY.md` ·
5. `ENTERPRISE_CONNECT_ROOT_HOST_DETECTION.md` · 6. `ENTERPRISE_CONNECT_WHITELABEL.md` ·
7. `ENTERPRISE_CONNECT_CHILD_ONBOARDING.md` · 8. `ENTERPRISE_CONNECT_CREDENTIALS.md` ·
9. `ENTERPRISE_CONNECT_RELEASE_API.md` · 10. `ENTERPRISE_CONNECT_QC_PROPAGATION.md` ·
11. `ENTERPRISE_CONNECT_WEBHOOKS.md` · 12. `ENTERPRISE_CONNECT_SECURITY.md` ·
13. `ENTERPRISE_CONNECT_DATA_MODEL.md` · 14. `MUSICDESK_PLATFORM_REQUIRED_CHANGES.md` ·
15. `MUSICDESK_LICENSING_PORTAL_UPDATES.md`. (README + CHANGELOG.md + CHANGELOG.txt live in the
addon root so every zip carries the changelog.)

---

## 9. Phased plan

- **Phase 0 — Scaffold.** `plugin.json`, service provider, config, permissions, nav section,
  empty migrations, README + CHANGELOG, this doc + progress doc. Addon activates and tests boot.
- **Phase 1 — Identity & root-host.** `enterprise_installations`, root-host detection service
  (portal client + fallback), host-migration wiring, production-lock for unconnected child, core
  section hooks. Tests: root/child detection, invalid license, migration.
- **Phase 2 — Connection & credentials.** Child onboarding (key→validate→config→connect),
  `enterprise_connections`/`enterprise_credentials`, My Profile credential issuance (OTP, hash,
  rotation/revocation), SSRF validator. Tests: connect, credential lifecycle, SSRF.
- **Phase 3 — White-label.** User-edit toggles, `enterprise_user_settings`, white-label requests
  up-chain + root approval, domain authorization. Tests: propagation + server-side enforcement.
- **Phase 4 — Release API + propagation.** `enterprise_release_mappings`, chunked media transfer,
  mirror releases via `ReleaseService`/`TrackService`, ISRC/UPC carry, "via domain" label. Tests:
  submission, ISRC/UPC preservation, provenance.
- **Phase 5 — QC propagation.** `QcEvent` observer, per-tier enable, auto-accept+forward when
  disabled, approval/rejection/revert cascade. Tests: multi-tier QC, revert cascade.
- **Phase 6 — Webhooks.** Endpoints/events/deliveries, HMAC, idempotency, retries, loop guard,
  logs UI. Tests: idempotency/retry/ordering/loop/HMAC.
- **Phase 7 — Admin UI.** Overview, hierarchy, connected installs, sync monitoring, webhook logs,
  enterprise audit logs, allowance, QC config.
- **Phase 8 — Harden, docs, build.** Finish the 15 docs, run full addon tests + migrations, build
  + sign the zip, verify it opens with the portal packager.

---

## 10. Model-delegation plan

- **Strongest reasoning (this session, Opus):** architecture, root-host/hierarchy, parent-child
  security + HMAC/SSRF, QC propagation + revert cascade, licensing/portal integration, and review
  of every security-sensitive file.
- **Sonnet/Haiku subagents (routine, independent):** migrations from the §5 schema, CRUD/admin
  Livewire + Blade pages, email templates (OTP, white-label request), the descriptive docs
  (3–13), and repetitive test fixtures — each only when the files are genuinely independent.
- Parallelize only non-overlapping files; security-critical code is written and reviewed here, not
  delegated.

---

## 11. Key risks / open questions

- Portal endpoints for root-host + domain authorization don't exist yet → addon must degrade
  gracefully and the portal doc must be exact enough to implement. **No feature is marked done
  until its code exists.**
- Production-lock mechanism needs the least-invasive core hook; decided in Phase 1.
- Cross-installation testing is simulated in one DB (faked HTTP) — real multi-install verification
  needs a staging deployment the user drives; noted, not faked.
- The task brief's `App\Support\EnforcesLicense` is actually `App\Livewire\Concerns\EnforcesLicense`
  (corrected above).
