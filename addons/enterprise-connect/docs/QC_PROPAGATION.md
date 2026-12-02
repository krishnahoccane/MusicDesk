# Enterprise Connect — Multi-tier QC propagation

QC propagation **reuses the v4.4.1 `QcWorkflowEngine`**. The engine fires no
Laravel events, so the add-on reacts to the engine's own immutable `QcEvent` audit
rows (via `QcEventObserver`) and drives the **same** engine to move a release on.
`QcPropagator` is the orchestrator.

## Per-tier QC stage

Each installation has a QC stage flag — `enterprise_installations` self-node
`meta.qc_enabled` (default on), toggled on **Enterprise → Overview**. It governs
**only this node's stage**:

- **enabled** → the release sits in this tier's QC queue; a reviewer approval that
  completes the workflow forwards it up.
- **disabled** → **auto-accept**: the service actor drives `approveStep` to
  completion, which forwards it up.

Disabling one tier can **never** bypass another: a disabled C auto-accepts and
forwards to B, and B still runs its own QC.

## Up the chain

On `completed`:

- if there is a parent → forward up via `ReleaseSubmission` (origin identity +
  ISRC/UPC preserved);
- if there is no parent (the **root**) → the release is approved enterprise-wide,
  and the approval cascades down to the origin.

An inbound complete mirror enters QC through `release/finalize` →
`QcPropagator::ingest()`.

## Down the chain

A decision travels to the child the release arrived from, hop by hop, until the
origin:

- **approval** relays down without reopening an already-passed release;
- **rejection / return-to-submitter** reopens this node's (closed) submission and
  makes the release editable again, then relays further down;
- the **original reason** and the **deciding tier** (`source_domain`) are preserved
  unchanged across every hop;
- the **origin leaf** is the end of the chain — it reflects the decision locally
  and sends nothing further.

A revert to an earlier QC *step* is internal to a tier's own workflow and is **not**
propagated; only a return-to-submitter is.

```
E submits ─(passes/auto)▶ D ─▶ C ─▶ B ─▶ A (root)
A approves ───────────────────────────────▶ relays down ─▶ E (final)
B rejects "fix ℗ line" ─▶ C ─▶ D ─▶ E  (reason + "via B" preserved; E editable)
```

## Re-entrancy guard

While `QcPropagator` drives the engine itself (auto-accept, applying an upstream
decision), a static guard makes the observer ignore the events it causes, so the
system never treats its own driving as a fresh local reviewer decision.

## Webhooks

Key moments emit webhook events (`release.forwarded`, `qc.approved`,
`qc.rejected`, `qc.reverted_user`) — best-effort, so a webhook failure never breaks
QC. See [WEBHOOKS.md](WEBHOOKS.md).
