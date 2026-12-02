# Enterprise Connect — Release API

Releases move up the chain by being **mirrored** on each parent using the **core**
release pipeline. Nothing here is a second release engine, and **no identifier is
ever minted upstream**.

## Identifiers are minted once, at origin

The UPC and each track ISRC are created at the origin and **carried unchanged** up
the chain. `ReleaseMirror` sets them from the payload and preserves them; the
origin `node_uuid`, origin domain and origin release id travel with every hop and
are recorded in `enterprise_release_mappings`.

## Up the chain (child side)

`ReleaseSubmission::submitToParent()`:

1. ensure a local mapping (origin = self for a release we created);
2. build the payload (`ReleasePayload`) — metadata, artists, tracks, credits,
   UPC/ISRC, `audio_sha256`;
3. `POST /enterprise/release/submit` (signed);
4. stream each master (per ISRC) and the artwork in integrity-checked chunks;
5. `POST /enterprise/release/finalize` — tells the parent the mirror is complete so
   it enters the parent's QC stage.

## On the parent (mirror)

`ReleaseMirror::apply()` runs inside `Auth::setUser(service actor)` so artist-
account scope and `created_by` resolve, then:

- find-or-create reference entities (`EntityResolver`: genre, language, mood,
  artist, contributor);
- create/update the release and tracks via `ReleaseService` / `TrackService`;
- record provenance in `enterprise_release_mappings`;
- **idempotent** on `(origin_node_uuid, origin_release_id)` — a repeat submission
  updates the mirror, never duplicates it.

## Secure chunked media

`MediaReceiver` accepts media over the **signed node channel** (no public URLs):

- declared size + MIME checked on `init`;
- each chunk is `sha256`-verified, applied **in order**, against a running size
  cap;
- on `complete`, the assembled file's `sha256` and exact size must match and the
  sniffed MIME must be in the allowlist, then it is attached via core
  `setAudio` / `setArtwork`.

## "Submitted By … via https://child-domain"

`EnterpriseReleaseMapping::submittedByLabel()` returns the trusted label: the
submitter name + `via https://<child-domain>`, where the domain comes from the
**authenticated connection** the release arrived on — never a field the submitter
supplied. This is what the QC queue shows (spec #11).
