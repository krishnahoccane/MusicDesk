# Enterprise Connect

Chain-based multi-tier label hierarchy for MusicDesk/LabelDesk. Connect installations
parent-to-child (Label A → B → C → D → E), propagate releases, metadata edits, takedowns and
Quality Control decisions up the chain to a **root host**, with white-label control, secure
node-to-node credentials, webhooks and enterprise audit logging.

- **Add-on code:** `enterprise_connect` · **Version:** 1.0.0 · **Requires core:** 4.4.1
- **Namespace:** `LabelDesk\Addons\EnterpriseConnect\`

## Principles

- **Reuse, never duplicate.** Releases/tracks go through the core `ReleaseService`/`TrackService`;
  QC goes through the v4.4.1 `QcWorkflowEngine`; takedowns through `DistributionService`; licensing
  and host migration through the existing licensing services. This add-on is orchestration and
  transport only.
- **Each installation keeps its own database and records.** Nodes exchange data over authenticated
  HTTPS; there is no shared database and no cross-database foreign keys.
- **Root host is auto-detected** by comparing the installation's normalized `config('app.url')`
  domain to the domain registered as the enterprise root in the licensing portal — never the HTTP
  Host header.
- **ISRC/UPC are minted once at origin and never regenerated upstream** (the core pipeline already
  never mints them; the add-on carries and preserves them).

## Documentation

See [`docs/`](docs/) — start with
[`ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md`](docs/ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md) for the
architecture and phased plan, and [`ENTERPRISE_CONNECT_PROGRESS.md`](docs/ENTERPRISE_CONNECT_PROGRESS.md)
for current status. Platform- and portal-side changes are specified in
`MUSICDESK_PLATFORM_REQUIRED_CHANGES.md` and `MUSICDESK_LICENSING_PORTAL_UPDATES.md`.

## Tests

```
php vendor/bin/phpunit addons/enterprise-connect
```

## Build (signed zip)

```
php scripts/build-plugin.php addons/enterprise-connect --key=<path to plugin-signing.key>
```

The signing key lives on the MusicDesk.tech side and is never committed or shipped.
