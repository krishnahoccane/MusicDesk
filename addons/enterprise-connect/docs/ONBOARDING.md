# Enterprise Connect — Child onboarding

A new child joins the chain by connecting to its immediate parent. Until it is
connected, **production is locked**: releases cannot be changed (enforced
server-side, see [SECURITY.md](SECURITY.md)).

## The flow

```
1. Parent issues a credential         (My Profile → credentials; see CREDENTIALS.md)
2. Child enters parent endpoint +     (Settings → Enterprise Connect)
   client id / secret
3. Child → POST /enterprise/connect   (HTTPS, SSRF-checked)
      headers: X-Enterprise-Client-Id / -Client-Secret
      body:    child_domain, child_node_uuid
4. Parent verifies the credential, binds it to the authorized domain,
   records the child connection, returns:
      parent_domain, parent_node_uuid, root_domain, depth, hmac_secret
5. Child stores the parent connection (secrets encrypted), unlocks production.
```

The credential is **domain-bound**: a request whose `child_domain` does not match
the credential's authorized domain is refused (403), so a leaked credential cannot
be used from another host.

## Production lock

`ProductionLock` registers a core **write guard** (`PluginRegistry::writeGuard`,
consulted by `LicenseService::allowsWrites()`), so both `LicenseMiddleware` and the
`EnforcesLicense` Livewire trait honour it. A detected-but-unconnected child blocks
data-changing requests and the Settings page shows why; connecting clears it.

## Services

- `ChildOnboarding` — child side: SSRF-checked handshake, stores the encrypted
  shared secret, unlocks production.
- `ConnectController` — parent side: domain-bound credential check, records the
  `from_child` connection, assigns depth, returns the shared HMAC secret, writes an
  `connection.connected` audit entry.
