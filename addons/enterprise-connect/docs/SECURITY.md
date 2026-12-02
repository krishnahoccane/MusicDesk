# Enterprise Connect — Security

Enterprise Connect crosses trust boundaries (independent installs, each with its
own operators), so security is enforced at the service layer, never only in the UI.

## HTTPS only

Every node-to-node and webhook URL must be `https://`. Non-HTTPS endpoints are
rejected at configuration time and again at send time.

## SSRF protection (`SsrfGuard`)

`assertUrl()` is **fail-closed**:

- requires HTTPS;
- blocks configured hosts, suffixes and literals, plus loopback, private,
  link-local, ULA, CGNAT and cloud-metadata ranges;
- resolves **all** IPs for the host and checks each (`FILTER_FLAG_NO_PRIV_RANGE |
  NO_RES_RANGE` + CIDR list);
- re-checks at send time (DNS-rebinding);
- treats an unresolvable host as unsafe.

## Request signing & replay protection (`RequestSigner`)

HMAC-SHA256 over a canonical string (`METHOD\n/path\ntimestamp\nnonce\nsha256(body)`).
`verify()` enforces a timestamp skew window (`signature_skew`) and a **single-use
nonce** (atomic `Cache::add`, remembered for `nonce_ttl`) — a replayed request is
rejected. `AuthenticateNode` keys the shared secret by client id and attaches the
verified peer (`source: child|parent`), scoping each request to one chain; a
revoked credential or connection is refused.

## Webhook signing (`WebhookSigner`)

HMAC-SHA256 over `timestamp\nbody`, with a skew check on verify. Each delivery
carries the `event_id` so receivers stay idempotent.

## Secrets at rest

- Client secrets are **hashed** (`Hash::make`, shown once).
- Shared HMAC secrets and stored connection secrets use the Eloquent `encrypted`
  cast.
- The signing key for building add-on packages lives **only** on the MusicDesk.tech
  (portal) side and is never committed or shipped.

## Server-side enforcement

- **Production lock** for an unconnected child routes through
  `LicenseService::allowsWrites()`, so both middleware and the `EnforcesLicense`
  trait honour it.
- White-label domains are authorized server-side and only after **root** approval.
- Inbound release/QC/white-label/webhook endpoints are all behind `node.auth`.

## Identity

Authority is decided from the license activation / `config('app.url')`, **never**
the HTTP `Host` header (see [ROOT_HOST.md](ROOT_HOST.md)).

## Rate limiting

The config exposes a throttle window for the credential/OTP and connect endpoints;
tune `throttle` in `config/enterprise-connect.php` for your deployment.
