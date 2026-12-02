# Changelog — Enterprise Connect

All notable changes to the Enterprise Connect add-on are documented here. This add-on follows
[semantic versioning](https://semver.org). Both `CHANGELOG.md` and `CHANGELOG.txt` ship in every
packaged zip.

## [1.0.0] — unreleased

Initial release — chain-based multi-tier label hierarchy (Label A root ▶ B ▶ C ▶ D ▶ E, each child
talking only to its immediate parent; every install keeps its own database and records).

### Added
- **Scaffold**: manifest (`enterprise_connect`, requires core 4.4.1), service provider,
  configuration, enterprise permissions (`enterprise.view/manage/approve/credentials`).
- **Identity & root-host**: installation `node_uuid` + canonical domain (never the HTTP Host header);
  fail-closed root-host detection (portal-first, local fallback, unknown); secure host migration that
  preserves `node_uuid` on top of the core license transfer.
- **Connection & credentials**: SSRF guard, HMAC-SHA256 request signing with timestamp + single-use
  nonce replay guard; credential issue/rotate/revoke (secret hashed, shown once) with email-OTP; the
  parent/child connection handshake; production lock for an unconnected child via a core write guard.
- **White-label**: per-user settings on the user-edit screen, enforced server-side; requests
  propagate up to the root and decisions route back down; loop guard + idempotency; no domain live
  without root approval.
- **Release API**: mirror releases through the core `ReleaseService`/`TrackService` (never a second
  engine); UPC/ISRC minted once at origin and preserved; idempotent mirrors; integrity-checked
  chunked media; trusted "Submitted By … via https://child-domain".
- **Multi-tier QC**: reuse the v4.4.1 `QcWorkflowEngine` via its audit rows; per-tier QC enable
  (disabled = auto-accept + forward); approval/rejection/return cascade down preserving reason and
  deciding tier.
- **Webhooks**: endpoints/events/deliveries; HMAC signing + timestamp; event-id idempotency; monotonic
  ordering; retries with backoff (dead at the cap); loop prevention; background delivery (no cron);
  inbound receive endpoint.
- **Admin UI**: Enterprise section — Overview (hierarchy, root-host, children, white-label requests,
  QC config, sync), Webhooks management, and the enterprise audit log.
- **Docs**: architecture, hierarchy, root-host, onboarding, credentials, white-label, release API, QC
  propagation, webhooks, security, data model, required platform changes, and required licensing-portal
  updates.
- Builds a signed package accepted by the portal `PluginPackager` (verified end-to-end).
