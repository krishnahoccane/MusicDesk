# Enterprise Connect — Root-host detection & host migration

The **root host** is the top of the chain (Label A). Knowing whether *this* install
is the root — and, if not, which domain is — must be **trustworthy**, because the
root authorizes white-label domains and is the final QC authority.

## Never trust the HTTP Host header

`NodeIdentity` derives this installation's canonical domain from the **license
activation** (`LicenseActivation.application_url`), falling back to
`config('app.url')` — the same normalization the license server uses. The inbound
HTTP `Host` header is **never** used to decide identity or authority;
`hostMatchesCanonical()` exists only to raise a warning.

## Fail-closed detection

`RootHostDetector::detect()` returns a `RootHostStatus` and is fail-closed:

1. **Portal first** — ask the licensing portal
   (`POST /license/v1/enterprise/root-host`, see
   [MUSICDESK_LICENSING_PORTAL_UPDATES.md](MUSICDESK_LICENSING_PORTAL_UPDATES.md)).
   This install is root **only** when the portal says `is_root` **and** our own
   canonical domain equals the registered root domain (a double check — one source
   alone can never elevate us).
2. **Local fallback** — a configured `root_host_fallback_domain`; root only if it
   equals our own domain.
3. **Unknown** — if neither resolves, we are **not** root and `resolved()` is
   false. Nothing is assumed.

`sync()` persists the result onto the self node.

## Secure host migration

When an installation moves to a new domain, `HostMigration` builds on the core
`LicenseActivationService::transfer()`:

- the `node_uuid` (hierarchy identity) is **preserved**;
- the root host is **re-detected** at the new domain;
- a non-HTTPS target is **rejected**.

The portal-side support for enterprise host migration (so the parent/children learn
the new domain) is specified in the portal updates doc.
