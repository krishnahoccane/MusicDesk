# Enterprise Connect — API credentials

Credentials let one node authenticate to another. They are issued under **My
Profile → Enterprise Connect** by a user with `enterprise.credentials`.

## Issuance flow

```
1. Confirm your account password
2. Receive a one-time code by email (OTP), confirm it
3. Confirm the authorized domain the credential may act from
4. The system issues:  Client ID  +  Client Secret   (secret shown once)
```

- The **secret is hashed** (`Hash::make`) and shown exactly once; it is never
  recoverable afterwards.
- A separate **shared HMAC secret** is stored (encrypted) for signing node-to-node
  requests once the connection is established.
- The credential is **bound to one authorized domain**.

## Rotation & revocation

- **Rotate** issues a fresh secret and HMAC key and **invalidates the old ones
  immediately** — in-flight callers must re-authenticate.
- **Revoke** disables the credential; `AuthenticateNode` refuses a revoked
  credential (401).

## OTP

`OtpService` stores a hashed, single-use, attempt-limited code in the cache and
emails it via `CredentialOtpMail`. This keeps issuance tied to a real, mailbox-
verified operator action.

## Services

- `CredentialService` — `issue` / `rotate` / `revoke` / `verify` (the verify path
  updates `last_used_at` quietly and checks the hash + authorized domain).
- `OtpService` + `CredentialOtpMail`.
- `EnterpriseCredential` model — `hmac_secret` encrypted, `client_secret_hash`
  hashed, `scopeActive()` excludes revoked rows.
