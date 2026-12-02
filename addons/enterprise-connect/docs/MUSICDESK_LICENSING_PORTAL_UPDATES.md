# MusicDesk Licensing Portal — required updates

Enterprise Connect works today with the **existing** portal (addon-key validation
via `AddonLicenseService`, package signing/verification via `PluginPackager` with
`PluginKeys::publicKey()`). The items below are the portal-side additions the
chain needs for the root-host and domain features to be fully authoritative. The
client code is already written and **degrades safely** when an endpoint is absent,
so these can ship incrementally.

Repo: `E:\Claude Applications\MusicDesk-Frontend` (`App\Licensing\…`).

## 1. Enterprise root-host registration + lookup

The portal is the trusted source for "who is the root host of this enterprise".

- **Schema**: on the enterprise/account record, store the **registered root
  domain** and an **enterprise id** grouping the member installations. Add a
  `root_host_domain` column (normalized, same rules as activations) and a flag per
  activation for whether it is the enterprise root.
- **Endpoint**: `POST /license/v1/enterprise/root-host`
  - Auth: the add-on's existing addon-token (same scheme as other license calls).
  - Request: the caller's installation id + normalized domain.
  - Response: `{ enterprise_id, is_root: bool, root_domain: string|null }`.
  - The add-on treats the install as root only when `is_root` **and** its own
    canonical domain equals `root_domain` (double check). Consumed by
    `EnterprisePortalClient` / `RootHostDetector`.

## 2. Enterprise membership at onboarding

So a parent can confirm a connecting child belongs to the same enterprise:

- **Endpoint**: `GET /license/v1/enterprise/membership?domain=…` (or extend the
  existing addon-key validation response to include `enterprise_id`).
- Lets the parent reject a credential presented from an install outside the
  enterprise, in addition to the existing domain binding.

## 3. Domain authorization record (optional, recommended)

White-label domains are approved by the **root host** today. To make approvals
portal-visible (and survive a root re-host):

- **Schema**: an `enterprise_authorized_domains` table keyed by `enterprise_id`
  (domain, status, approved_at).
- **Endpoints**: `POST /license/v1/enterprise/domains` (root records an approval)
  and `GET …/domains` (members read the authorized set).
- The add-on remains the enforcement point; the portal becomes the durable record.

## 4. Enterprise host migration

When a member install changes domain (`HostMigration` on top of
`LicenseActivationService::transfer()`):

- the transfer must **preserve** the enterprise membership and, if the install is
  the root, **update** `root_host_domain` atomically;
- re-point the portal's root lookup so parents/children re-resolve the new domain;
- reject a non-HTTPS target (the client already does).

## Not required

No change to package signing: the add-on builds a standard signed ZIP that the
existing `PluginPackager::verifyFile()` accepts (verified against
`PluginKeys::publicKey()` — confirmed end-to-end with
`enterprise-connect-1.0.0.zip`).
