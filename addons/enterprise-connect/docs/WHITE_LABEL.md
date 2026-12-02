# Enterprise Connect — White-label

White-label settings are configured per user on **`/users/{id}/edit`** (rendered
through the core `userFormSection` hook). They are enforced **server-side** in
`WhiteLabelService`, never only in the UI:

- white-label dashboard + custom domain,
- the QC module toggle for that user,
- whether the user may grant white-label to their own children.

## A domain is never live until the root approves

A custom domain only becomes authorized once the **root host** has approved it.
Approval propagates up and the decision propagates back down:

```
child sets a domain ─▶ raiseRequest ─▶ (up the chain, signed) ─▶ root
root authorizes locally / receiveRequest at each hop
root decision ─▶ routeDecisionDown (via received_from_domain) ─▶ … ─▶ origin
origin: applyApprovalToSubject + authorizeDomain  (approved_by_root = true)
```

- **Root**: authorizes locally and immediately.
- **Child**: raises a request that travels up to the root; the decision is routed
  back down to the originating install and applied to the subject user.

## Loop & duplicate safety

- Each request carries a `hop_path`; a node that sees its own id in the path
  **drops** the request (loop guard).
- Requests are idempotent by `request_uuid` (a replay is a no-op).
- The decision is routed down using `received_from_domain` recorded on the way up,
  so it reaches exactly the child it came from.

## Where it lives

- `WhiteLabelService` — `saveSettings`, `raiseRequest`, `receiveRequest`,
  `approve` / `reject`, `receiveDecision`, `routeDecisionDown`,
  `applyApprovalToSubject`, `authorizeDomain`.
- `WhiteLabelController` — inbound request (up) / decision (down), behind
  `node.auth`.
- Models: `EnterpriseUserSetting`, `EnterpriseWhitelabelRequest`,
  `EnterpriseDomain`.
