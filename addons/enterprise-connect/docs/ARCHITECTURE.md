# Enterprise Connect — Architecture

Enterprise Connect turns independent LabelDesk installations into a **chain-based
multi-tier hierarchy**:

```
Label A (root host)  ▶  Label B  ▶  Label C  ▶  Label D  ▶  Label E
         depth 0          1           2           3           4
```

Each node talks **only to its immediate parent and its immediate children**. There
is no direct contact between distant nodes; multi-tier reach is achieved by each
node forwarding on receipt. Every installation keeps its **own database and its own
release records** — identity across installations is the opaque `node_uuid` (the
other install's installation id) plus its normalized domain, never a shared or
cross-database foreign key.

## Layering

The add-on is an **orchestration and transport layer**. It never re-implements the
platform; it reuses:

- the core release pipeline — `ReleaseService` / `TrackService` (see
  [RELEASE_API.md](RELEASE_API.md));
- the v4.4.1 Quality Control engine — `QcWorkflowEngine` (see
  [QC_PROPAGATION.md](QC_PROPAGATION.md));
- the licensing + host-migration machinery — `LicenseService`,
  `LicenseActivationService::transfer()` (see [ROOT_HOST.md](ROOT_HOST.md)).

It extends the platform only through the add-on framework
(`AddonServiceProvider` + `PluginRegistry`): navigation, permissions, settings
tabs, user-form / profile sections, a write guard, a background task, web/api
routes and Livewire components. The small set of **new** core extension points it
needed is documented in
[MUSICDESK_PLATFORM_REQUIRED_CHANGES.md](MUSICDESK_PLATFORM_REQUIRED_CHANGES.md).

## The two directions of flow

- **Up the chain** (origin → root): releases, their media, metadata edits,
  takedowns, white-label requests and "QC passed here" signals.
- **Down the chain** (root → origin): QC approvals, rejections and returns, and
  white-label decisions.

```
          release / white-label request / "passed here"
   origin ───────────────────────────────────────────▶ root
          ◀───────────────────────────────────────────
               approval / rejection / return / decision
```

## Transport & trust

Every node-to-node call is **HMAC-SHA256 signed** over SSRF-checked HTTPS, with a
timestamp window and a single-use nonce (replay protection). The receiver
authenticates the caller by client id and attaches a verified `enterprise_peer`
(`source: child|parent`) so every request is scoped to one chain. See
[SECURITY.md](SECURITY.md).

## Data model

See [DATA_MODEL.md](DATA_MODEL.md) for the tables: installations, connections,
credentials, user settings, white-label requests, domains, release mappings,
webhook endpoints/events/deliveries and the enterprise audit log.
